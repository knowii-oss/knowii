<?php

namespace App\Support\AudienceImports;

use App\Enums\KnowiiInvitationImportRefusal;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\MemberTag;
use App\Support\InvitationImports\InvitationCsvRecord;

/**
 * The mapping file of the import of an audience file (#1396, ADR 0079): JSON, written by the operator for one export.
 * The platform knows no tool: every column name and every value of the export is here.
 *
 *     {
 *       "email_column": "Email",
 *       "invite": { "column": "Status", "values": { "Member": true, "Invited": false } },
 *       "hidden_from_member_list": { "column": "Show in directory", "values": { "Yes": false, "No": true } },
 *       "labels": [
 *         { "column": "Tags", "separator": ",", "values": {
 *           "Founding member": { "access_groups": ["Paid"], "member_tags": ["Founder"] },
 *           "Newsletter": {}
 *         } }
 *       ]
 *     }
 *
 * - `email_column` is required. Without `invite` every row is selected. Without `hidden_from_member_list` nobody is
 *   hidden. `labels` gives each value of a column (split on its separator, a comma by default) the access groups and the
 *   member tags of the platform that it gives, or nothing.
 * - Names and values are compared after a trim, with their case. An empty cell of `invite` or `hidden_from_member_list`
 *   must be listed (`""`) when the file holds one; an empty label cell gives nothing.
 * - Every problem refuses the run, with the full list (AudienceImportRefused): an unknown key, a column that the file
 *   does not have or holds twice, a value that the mapping does not list (a value with `@` is not printed), a group or a
 *   tag that the community does not have (never a new one), and a name with `|`.
 *
 * The JSON of a mapping, read with at most MAX_DEPTH levels of arrays, each value narrowed where it is read:
 *
 * @phpstan-type Json1 scalar|null
 * @phpstan-type Json2 scalar|array<array-key, Json1>|null
 * @phpstan-type Json3 scalar|array<array-key, Json2>|null
 * @phpstan-type Json4 scalar|array<array-key, Json3>|null
 * @phpstan-type Json5 scalar|array<array-key, Json4>|null
 * @phpstan-type Json6 scalar|array<array-key, Json5>|null
 * @phpstan-type Json array<array-key, Json6>
 * @phpstan-type Grant array{access_groups: list<string>, member_tags: list<string>}
 * @phpstan-type Label array{column: string, separator: non-empty-string, values: array<string, Grant>}
 */
final readonly class AudienceMapping
{
    public const string REFUSED = 'The mapping does not fit the file. Nothing was changed.';

    private const array KEYS = ['email_column', 'invite', 'hidden_from_member_list', 'labels'];

    private const array LABEL_KEYS = ['column', 'separator', 'values'];

    private const array GRANT_KEYS = ['access_groups', 'member_tags'];

    /**
     * The longest value or name that a problem prints
     */
    private const int SHOWN_LENGTH = 64;

    /**
     * The levels of arrays of a mapping: the object, `labels`, a label, its `values`, a value, its lists of names
     */
    private const int MAX_DEPTH = 6;

    /**
     * @param  array{column: string, values: array<string, bool>}|null  $invite
     * @param  array{column: string, values: array<string, bool>}|null  $hidden
     * @param  list<Label>  $labels
     * @param  list<string>  $problems  The problems of the mapping itself: records() gives them with those of the fit
     */
    public function __construct(
        public string $emailColumn,
        public ?array $invite,
        public ?array $hidden,
        public array $labels,
        public array $problems = [],
    ) {}

    /**
     * @throws AudienceImportRefused
     */
    public static function read(string $path): self
    {
        $json = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            throw new AudienceImportRefused('The mapping file cannot be read.');
        }

        return self::parse($json);
    }

    /**
     * @throws AudienceImportRefused
     */
    public static function parse(string $json): self
    {
        try {
            // The depth of json_decode() counts the values in the deepest array as one more level
            $decoded = json_decode($json, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AudienceImportRefused('The mapping file is not valid JSON, or it nests more than '.self::MAX_DEPTH.' levels.');
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new AudienceImportRefused('The mapping file holds no object.');
        }
        /** @var Json $data At most MAX_DEPTH levels of arrays: each value is narrowed where it is read */
        $data = $decoded;

        $problems = [];
        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $problems[] = 'The mapping has an unknown key: '.self::quote((string) $key);
            }
        }

        $emailColumn = $data['email_column'] ?? null;
        if (! is_string($emailColumn) || trim($emailColumn) === '') {
            $problems[] = 'The mapping needs "email_column": the name of the column of the addresses';
            $emailColumn = '';
        }
        $invite = self::choice($data, 'invite', $problems);
        $hidden = self::choice($data, 'hidden_from_member_list', $problems);
        $labels = self::labels($data, $problems);

        return new self(trim($emailColumn), $invite, $hidden, $labels, $problems);
    }

    /**
     * The records to check, from the selected rows of the file, in the order of the file. A later row with the address
     * of an earlier selected row is refused here (`duplicate_in_file`): a set holds at most 1000 rows, and the checks of
     * a set see only that set.
     *
     * @return array{records: list<InvitationCsvRecord>, not_selected: int, duplicates: list<array{row: int, reason: KnowiiInvitationImportRefusal, detail: string}>}
     *
     * @throws AudienceImportRefused
     */
    public function records(AudienceFile $file, Community $community): array
    {
        $problems = $this->problems;
        $columnProblems = [];
        $columns = $this->columns($file, $columnProblems);
        array_push($problems, ...$columnProblems);
        $this->checkNames($community, $problems);
        // Without its columns, the values of the file cannot be read
        if ($columnProblems !== [] || $this->emailColumn === '') {
            throw new AudienceImportRefused(self::REFUSED, $problems);
        }

        /** @var array<string, array<string, int>> $unknown */
        $unknown = [];
        $records = [];
        $notSelected = 0;
        $duplicates = [];
        /** @var array<string, int> $firstRowOf */
        $firstRowOf = [];

        foreach ($file->rows as $number => $cells) {
            $selected = true;
            if ($this->invite !== null) {
                $value = self::cell($cells, $columns, $this->invite['column']);
                if (! array_key_exists($value, $this->invite['values'])) {
                    $unknown[$this->invite['column']][$value] = ($unknown[$this->invite['column']][$value] ?? 0) + 1;
                } else {
                    $selected = $this->invite['values'][$value];
                }
            }

            $hide = false;
            if ($this->hidden !== null) {
                $value = self::cell($cells, $columns, $this->hidden['column']);
                if (! array_key_exists($value, $this->hidden['values'])) {
                    $unknown[$this->hidden['column']][$value] = ($unknown[$this->hidden['column']][$value] ?? 0) + 1;
                } else {
                    $hide = $this->hidden['values'][$value];
                }
            }

            $groups = [];
            $tags = [];
            foreach ($this->labels as $label) {
                foreach (explode($label['separator'], self::cell($cells, $columns, $label['column'])) as $part) {
                    $value = trim($part);
                    if ($value === '') {
                        continue;
                    }
                    $grant = $label['values'][$value] ?? null;
                    if ($grant === null) {
                        $unknown[$label['column']][$value] = ($unknown[$label['column']][$value] ?? 0) + 1;

                        continue;
                    }
                    array_push($groups, ...$grant['access_groups']);
                    array_push($tags, ...$grant['member_tags']);
                }
            }

            if (! $selected) {
                $notSelected++;

                continue;
            }

            $email = self::cell($cells, $columns, $this->emailColumn);
            $address = mb_strtolower($email);
            if ($address !== '' && isset($firstRowOf[$address])) {
                $duplicates[] = ['row' => $number, 'reason' => KnowiiInvitationImportRefusal::DuplicateInFile, 'detail' => (string) $firstRowOf[$address]];

                continue;
            }
            if ($address !== '') {
                $firstRowOf[$address] = $number;
            }
            $records[] = new InvitationCsvRecord(
                rowNumber: $number,
                email: $email,
                accessGroups: implode('|', array_values(array_unique($groups))),
                tags: implode('|', array_values(array_unique($tags))),
                hiddenFromMemberList: $hide,
            );
        }

        foreach ($unknown as $column => $values) {
            foreach ($values as $value => $count) {
                $problems[] = 'Column '.self::quote($column).' holds a value that the mapping does not list: '.self::shown((string) $value).' ('.$count.($count === 1 ? ' row)' : ' rows)');
            }
        }
        if ($problems !== []) {
            throw new AudienceImportRefused(self::REFUSED, $problems);
        }

        return ['records' => $records, 'not_selected' => $notSelected, 'duplicates' => $duplicates];
    }

    /**
     * The columns of the file that the mapping reads: the reader keeps only their cells
     *
     * @return list<string>
     */
    public function columnNames(): array
    {
        $names = [$this->emailColumn];
        if ($this->invite !== null) {
            $names[] = $this->invite['column'];
        }
        if ($this->hidden !== null) {
            $names[] = $this->hidden['column'];
        }
        foreach ($this->labels as $label) {
            $names[] = $label['column'];
        }

        return array_values(array_unique($names));
    }

    /**
     * The cell of a column in a row, empty when the row is shorter
     *
     * @param  array<int, string>  $cells
     * @param  array<string, int>  $columns
     */
    private static function cell(array $cells, array $columns, string $column): string
    {
        return $cells[$columns[$column] ?? -1] ?? '';
    }

    /**
     * The index of each column of the mapping in the header of the file
     *
     * @param  list<string>  $problems
     * @return array<string, int>
     */
    private function columns(AudienceFile $file, array &$problems): array
    {
        $columns = [];
        foreach ($this->columnNames() as $name) {
            $found = array_keys($file->header, $name, true);
            if ($found === []) {
                $problems[] = 'The file has no column '.self::quote($name);
            } elseif (count($found) > 1) {
                $problems[] = 'The file has the column '.self::quote($name).' twice';
            } else {
                $columns[$name] = $found[0];
            }
        }

        return $columns;
    }

    /**
     * Every group and tag of the mapping exists in the community: a group by its exact name, else by the one name equal
     * without the case; a tag by its name without the case (the rules of InvitationImportChecks). Never a new one. An
     * access group that an entitlement rule gives is not given by hand through an import (ADR 0079): a membership by hand
     * stays when the rule stops giving it (ADR 0047), and the rule gives the group at the join anyway
     *
     * @param  list<string>  $problems
     */
    private function checkNames(Community $community, array &$problems): void
    {
        $all = AccessGroup::query()->ofPeople()->where('community_id', $community->id)->withExists('rules')->get(['id', 'name']);
        $groups = $all->map(static fn (AccessGroup $group): string => $group->name)->all();
        $ruled = $all->filter(static fn (AccessGroup $group): bool => (bool) $group->getAttribute('rules_exists'))->map(static fn (AccessGroup $group): string => $group->name)->values()->all();
        $tags = MemberTag::query()->where('community_id', $community->id)->get(['name'])->map(static fn (MemberTag $tag): string => mb_strtolower($tag->name))->all();

        $wantedGroups = [];
        $wantedTags = [];
        foreach ($this->labels as $label) {
            foreach ($label['values'] as $grant) {
                array_push($wantedGroups, ...$grant['access_groups']);
                array_push($wantedTags, ...$grant['member_tags']);
            }
        }

        foreach (array_unique($wantedGroups) as $name) {
            $found = $name;
            if (! in_array($name, $groups, true)) {
                $matches = array_values(array_filter($groups, static fn (string $group): bool => mb_strtolower($group) === mb_strtolower($name)));
                if (count($matches) !== 1) {
                    $problems[] = $matches === []
                        ? 'The community has no access group '.self::quote($name)
                        : 'Two access groups of the community have the name '.self::quote($name).' in another case: write it exactly';

                    continue;
                }
                $found = $matches[0];
            }
            if (in_array($found, $ruled, true)) {
                $problems[] = 'The access group '.self::quote($found).' comes from an entitlement rule: leave it out, the rule gives it at the join';
            }
        }
        foreach (array_unique($wantedTags) as $name) {
            if (! in_array(mb_strtolower($name), $tags, true)) {
                $problems[] = 'The community has no member tag '.self::quote($name);
            }
        }
    }

    /**
     * `invite` or `hidden_from_member_list`: a column and its values, each true or false
     *
     * @param  Json  $data
     * @param  list<string>  $problems
     * @return array{column: string, values: array<string, bool>}|null
     */
    private static function choice(array $data, string $key, array &$problems): ?array
    {
        if (! array_key_exists($key, $data)) {
            return null;
        }
        $choice = $data[$key];
        if (! is_array($choice) || array_is_list($choice)) {
            $problems[] = self::quote($key).' needs an object with "column" and "values"';

            return null;
        }
        foreach (array_keys($choice) as $name) {
            if (! in_array($name, ['column', 'values'], true)) {
                $problems[] = self::quote($key).' has an unknown key: '.self::quote((string) $name);
            }
        }
        $column = $choice['column'] ?? null;
        $values = $choice['values'] ?? null;
        if (! is_string($column) || trim($column) === '') {
            $problems[] = self::quote($key).' needs "column": the name of a column of the file';
            $column = '';
        }
        if (! is_array($values) || $values === [] || array_is_list($values)) {
            $problems[] = self::quote($key).' needs "values": each value of the column, true or false';

            return null;
        }

        $read = [];
        foreach ($values as $value => $flag) {
            if (! is_bool($flag)) {
                $problems[] = self::quote($key).': the value '.self::shown((string) $value).' needs true or false';

                continue;
            }
            $read[trim((string) $value)] = $flag;
        }

        return ['column' => trim($column), 'values' => $read];
    }

    /**
     * `labels`: the columns whose values give access groups and member tags
     *
     * @param  Json  $data
     * @param  list<string>  $problems
     * @return list<Label>
     */
    private static function labels(array $data, array &$problems): array
    {
        $labels = $data['labels'] ?? [];
        if (! is_array($labels) || ! array_is_list($labels)) {
            $problems[] = '"labels" needs a list of columns';

            return [];
        }

        $read = [];
        foreach ($labels as $index => $label) {
            $at = '"labels" item '.($index + 1);
            if (! is_array($label) || array_is_list($label)) {
                $problems[] = $at.' needs an object with "column" and "values"';

                continue;
            }
            foreach (array_keys($label) as $name) {
                if (! in_array($name, self::LABEL_KEYS, true)) {
                    $problems[] = $at.' has an unknown key: '.self::quote((string) $name);
                }
            }
            $column = $label['column'] ?? null;
            $separator = $label['separator'] ?? ',';
            $values = $label['values'] ?? null;
            if (! is_string($column) || trim($column) === '') {
                $problems[] = $at.' needs "column": the name of a column of the file';

                continue;
            }
            if (! is_string($separator) || $separator === '') {
                $problems[] = $at.' needs a "separator" that is not empty';

                continue;
            }
            if (! is_array($values) || ($values !== [] && array_is_list($values))) {
                $problems[] = $at.' needs "values": each value of the column with what it gives';

                continue;
            }

            $grants = [];
            foreach ($values as $value => $grant) {
                $grants[trim((string) $value)] = self::grant($at, (string) $value, $grant, $problems);
            }
            $read[] = ['column' => trim($column), 'separator' => $separator, 'values' => $grants];
        }

        return $read;
    }

    /**
     * What a value of a label gives: `access_groups` and `member_tags`, lists of names of the platform
     *
     * @param  Json3  $grant
     * @param  list<string>  $problems
     * @return Grant
     */
    private static function grant(string $at, string $value, array|bool|float|int|string|null $grant, array &$problems): array
    {
        $read = ['access_groups' => [], 'member_tags' => []];
        if (! is_array($grant) || ($grant !== [] && array_is_list($grant))) {
            $problems[] = $at.': the value '.self::shown($value).' needs an object, {} when it gives nothing';

            return $read;
        }
        foreach ($grant as $key => $names) {
            if (! in_array($key, self::GRANT_KEYS, true)) {
                $problems[] = $at.': the value '.self::shown($value).' has an unknown key: '.self::quote((string) $key);

                continue;
            }
            if (! is_array($names) || ! array_is_list($names)) {
                $problems[] = $at.': '.self::quote((string) $key).' of the value '.self::shown($value).' needs a list of names';

                continue;
            }
            foreach ($names as $name) {
                $name = is_string($name) ? MemberTag::cleanName($name) : '';
                if ($name === '' || str_contains($name, '|')) {
                    $problems[] = $at.': '.self::quote((string) $key).' of the value '.self::shown($value).' needs names that are not empty and hold no |';

                    continue;
                }
                $read[$key][] = $name;
            }
        }

        return $read;
    }

    /**
     * A name or a value in a problem: without its control characters (a line break, an escape sequence of a terminal),
     * cut. The command escapes the tags of the console when it prints it
     */
    private static function quote(string $text): string
    {
        return '"'.mb_substr((string) preg_replace('/\p{Cc}/u', '', $text), 0, self::SHOWN_LENGTH).'"';
    }

    /**
     * A value of the file in a problem: one with `@` can be an address, and is not printed
     */
    private static function shown(string $value): string
    {
        return str_contains($value, '@') ? 'a value with @' : self::quote($value);
    }
}
