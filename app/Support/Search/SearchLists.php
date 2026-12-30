<?php

namespace App\Support\Search;

use App\Enums\KnowiiSearchKind;
use Illuminate\Support\Facades\DB;

/**
 * The first results of a question for one kind, in their order (#123, ADR 0099; design, 3.1 and 5): every word in the title, then the
 * exact words, then the newest.
 *
 * The database gives the newest matches fast, and not the first ones of this order. So the server asks for the newest that match, and when
 * there are more than an answer holds, also for the newest of each better group. Each list asks for the whole question, and reads only what
 * the reader can open, in the same statement.
 *
 * @phpstan-type Question array{wide: string, exact: string, title: string, isCut: bool}
 * @phpstan-type Entry object{id: int, item: int, space_id: int, written_at: string, in_title: bool, is_exact: bool}
 */
final class SearchLists
{
    /**
     * The results of a kind. Each list reads one more, to know that there are more
     */
    public const int MOST = 500;

    /**
     * The newest texts of the kind that say how many match
     */
    public const int SAMPLE = 1000;

    /**
     * To read a text of the walk costs much less than one through the index of the words: the walk starts at this part of the share where
     * both read the same number of texts
     */
    private const int WALK_IS_CHEAPER = 3;

    /**
     * The walk reads up to this many times the texts that it should need
     */
    private const int WALK_ENDS = 2;

    /**
     * @param  Question  $question
     * @param  int|null  $texts  How many texts of this kind the community has (SearchSizes). Null: few, or not known yet
     * @return array{entries: list<Entry>, isCapped: bool} At most MOST entries. `isCapped`: there are more
     */
    public static function first(KnowiiSearchKind $kind, int $communityId, SearchReach $reach, array $question, ?int $texts, SearchTime $time): array
    {
        $hasTitle = $kind !== KnowiiSearchKind::Comment;
        // The title is one more condition, never another question. The exact words are always inside the wide question
        $wide = $question['wide'];
        $asked = ['wide' => $wide];
        if ($question['exact'] !== $wide) {
            $asked['exact'] = $question['exact'];
        }
        if ($hasTitle) {
            $asked['title'] = "({$wide})&({$question['title']})";
            if (isset($asked['exact'])) {
                $asked['both'] = "({$question['exact']})&({$question['title']})";
            }
        }

        $list = new self($kind, $communityId, $reach->condition($kind), $question, $time);
        $shares = $texts !== null && $texts > self::SAMPLE ? $list->sample($asked) : [];
        $found = [];
        foreach ($asked as $name => $query) {
            foreach ($list->newest($query, $shares[$name] ?? 0, $texts) as $entry) {
                $found[$entry->id] = $entry;
            }
            if ($name === 'wide' && count($found) <= self::MOST) {
                // The other lists are inside this one
                break;
            }
        }
        usort($found, static fn (object $a, object $b): int => [$b->in_title, $b->is_exact, $b->written_at, $b->id] <=> [$a->in_title, $a->is_exact, $a->written_at, $a->id]);

        return ['entries' => array_slice($found, 0, self::MOST), 'isCapped' => count($found) > self::MOST];
    }

    /**
     * @param  array{string, list<string>}  $reach
     * @param  Question  $question
     */
    private function __construct(private readonly KnowiiSearchKind $kind, private readonly int $communityId, private readonly array $reach, private readonly array $question, private readonly SearchTime $time) {}

    /**
     * How many of the newest texts match each list, and are open to the reader
     *
     * @param  array<string, string>  $asked
     * @return array<string, int>
     */
    private function sample(array $asked): array
    {
        $this->time->limitTheNext();
        $counts = implode(', ', array_map(static fn (string $name): string => "count(*) filter (where s.words @@ ?::tsquery) as \"{$name}\"", array_keys($asked)));
        [$condition, $values] = $this->reach;

        /** @var array<string, int> */
        return (array) DB::selectOne("select {$counts} from ({$this->fromTheNewest()}) s where {$condition}", [...array_values($asked), ...$this->placeValues(self::SAMPLE), ...$values]);
    }

    /**
     * The newest texts that match, one more than an answer holds, by the way that reads less
     *
     * @return list<Entry>
     */
    private function newest(string $query, int $inSample, ?int $texts): array
    {
        $wanted = self::MOST + 1;
        if ($texts !== null && $inSample / self::SAMPLE >= sqrt($wanted / $texts) / self::WALK_IS_CHEAPER) {
            $entries = $this->walk($query, (int) ceil(self::WALK_ENDS * $wanted * self::SAMPLE / $inSample));
            if (count($entries) === $wanted) {
                return $entries;
            }
            // The word is frequent this week, and rare before
        }

        return $this->throughTheIndex($query);
    }

    /**
     * A frequent word: from the newest text back, until the list is full
     *
     * @return list<Entry>
     */
    private function walk(string $query, int $most): array
    {
        [$condition, $values] = $this->reach;

        return $this->entries("select s.* from ({$this->fromTheNewest()}) s where s.words @@ ?::tsquery and {$condition}", [...$this->placeValues($most), $query, ...$values]);
    }

    /**
     * A rare word: the index of the words gives every text that has it. The word of the community and of the kind is a part of the question.
     * `offset 0` keeps the two conditions apart, so the database reads no other index first
     *
     * @return list<Entry>
     */
    private function throughTheIndex(string $query): array
    {
        [$condition, $values] = $this->reach;

        return $this->entries("select s.* from (select * from search_entries where words @@ ?::tsquery offset 0) s where {$condition}", [SearchIndex::place($this->communityId, $this->kind)."&({$query})", ...$values]);
    }

    /**
     * The first entries of a statement in the order of their dates. What they say of the title and of the exact words is read for these only
     *
     * @param  list<int|string>  $values
     * @return list<Entry>
     */
    private function entries(string $sql, array $values): array
    {
        $this->time->limitTheNext();
        $order = 'order by s.written_at desc, s.id desc';

        /** @var list<Entry> */
        return DB::select(
            "select s.id, s.{$this->kind->column()} as item, s.space_id, s.written_at, s.words @@ ?::tsquery as in_title, s.words @@ ?::tsquery as is_exact"
            ." from ({$sql} {$order} limit ".(self::MOST + 1).') s',
            [$this->kind === KnowiiSearchKind::Comment ? '' : $this->question['title'], $this->question['exact'], ...$values],
        );
    }

    private function fromTheNewest(): string
    {
        return 'select * from search_entries where community_id = ? and kind = ? order by written_at desc, id desc limit ?';
    }

    /**
     * @return list<int>
     */
    private function placeValues(int $most): array
    {
        return [$this->communityId, $this->kind->value, $most];
    }
}
