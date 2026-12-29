<?php

namespace App\Actions\Files;

use App\Contracts\Files\ChangesFileAddresses;
use App\Enums\KnowiiSearchKind;
use App\Support\Files\TextAddresses;
use App\Support\Search\SearchIndex;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The rule of TextAddresses for the texts that are stored (#1945, ADR 0098). The database does the replacement in the row itself,
 * so a member who saves at the same moment loses nothing. The HTML gets the same rule as its text and is not rendered again.
 */
final class ChangeFileAddresses implements ChangesFileAddresses
{
    /**
     * The rows of one statement: a member who writes waits for one part at most
     */
    private const int PART = 1000;

    /**
     * A part runs again after a deadlock with another write, at most this many times in all
     */
    private const int ATTEMPTS = 3;

    /**
     * Every column of Markdown (App\Casts\TextWithAddresses) and its HTML. The copy of a moderation case is one too, without the
     * cast: it is the stored text, and it is compared with the text of now
     */
    private const array COLUMNS = [
        'posts' => ['body', 'body_html'],
        'comments' => ['body', 'body_html'],
        'chat_messages' => ['body', 'body_html'],
        'pages' => ['body', 'body_html'],
        'events' => ['body', 'body_html', 'notes', 'notes_html'],
        'space_lock_screens' => ['body', 'body_html'],
        'quiz_questions' => ['prompt', 'prompt_html', 'explanation', 'explanation_html'],
        'resource_captures' => ['markdown'],
        'moderation_cases' => ['content_copy'],
    ];

    /**
     * The columns that name the disk of an image
     */
    private const array DISKS = [
        ['uploads', 'disk'], ['users', 'avatar_disk'], ['resources', 'cover_image_disk'], ['resources', 'favicon_disk'], ['community_resources', 'captured_images_disk'],
    ];

    final public function change(bool $back = false, bool $dryRun = false): array
    {
        [$from, $to] = $back ? [TextAddresses::NOW, TextAddresses::BEFORE] : [TextAddresses::BEFORE, TextAddresses::NOW];
        if ($back) {
            self::assertOnThePublicDisk();
        }

        $counts = [];
        foreach (self::COLUMNS as $table => $columns) {
            // The migration also runs on a new database, before the migrations that add later columns
            $columns = array_values(array_intersect($columns, Schema::getColumnListing($table)));
            if ($columns === []) {
                continue;
            }
            $changed = $dryRun ? 0 : self::changeTable($table, $columns, $from, $to);
            $counts[$table] = ['changed' => $changed, 'left' => self::left($table, $columns, $from)];
        }
        Log::info('File addresses changed', ['back' => $back, 'dry_run' => $dryRun, 'changed' => array_sum(array_column($counts, 'changed')), 'left' => array_sum(array_column($counts, 'left'))]);

        return $counts;
    }

    /**
     * @param  list<string>  $columns
     */
    private static function changeTable(string $table, array $columns, string $from, string $to): int
    {
        [$has, $hasBindings] = self::has($columns, $from);
        $set = implode(', ', array_map(static fn (string $column): string => "{$column} = regexp_replace({$column}, ?, ?, 'g')", $columns));
        $setBindings = array_merge(...array_fill(0, count($columns), [TextAddresses::pattern($from), TextAddresses::replacement($to, '\\')]));

        $changed = 0;
        // Null for a table without rows
        [$first, $last] = [DB::table($table)->min('id'), DB::table($table)->max('id')];
        for ($id = is_int($first) ? $first : 1; $id <= (is_int($last) ? $last : 0); $id += self::PART) {
            $changed += self::changePart($table, "UPDATE {$table} SET {$set} WHERE id >= ? AND id < ? AND ({$has})", [...$setBindings, $id, $id + self::PART, ...$hasBindings]);
        }

        return $changed;
    }

    /**
     * An address can be in the words that a reader sees, in a block of code for example. So `search:build` makes the words of a changed
     * text again (#123). The migration of the addresses also runs before the one of the search
     *
     * @param  list<string|int>  $bindings
     */
    private static function changePart(string $table, string $update, array $bindings): int
    {
        $kind = array_find(KnowiiSearchKind::cases(), static fn (KnowiiSearchKind $kind): bool => $kind->table() === $table);
        if ($kind === null || ! Schema::hasTable('search_entries')) {
            return DB::update($update, $bindings);
        }

        return DB::transaction(static function () use ($kind, $update, $bindings): int {
            /** @var list<object{id: int}> $rows */
            $rows = DB::select($update.' RETURNING id', $bindings);
            SearchIndex::outdate($kind, array_column($rows, 'id'));

            return count($rows);
        }, self::ATTEMPTS);
    }

    /**
     * @param  list<string>  $columns
     */
    private static function left(string $table, array $columns, string $from): int
    {
        return DB::table($table)->where(static function (Builder $query) use ($columns, $from): void {
            foreach ($columns as $column) {
                $query->orWhere(static fn (Builder $one): Builder => $one->where($column, 'like', '%/'.$from.'/%')->where($column, '~', TextAddresses::pattern($from)));
            }
        })->count();
    }

    /**
     * The rows that have an address to change. The simple search comes first: the pattern then reads few rows
     *
     * @param  list<string>  $columns
     * @return array{string, list<string>}
     */
    private static function has(array $columns, string $from): array
    {
        return [
            implode(' OR ', array_map(static fn (string $column): string => "({$column} LIKE ? AND {$column} ~ ?)", $columns)),
            array_merge(...array_fill(0, count($columns), ['%/'.$from.'/%', TextAddresses::pattern($from)])),
        ];
    }

    /**
     * An address of before leads to the folder of the public disk and to nothing else
     */
    private static function assertOnThePublicDisk(): void
    {
        $elsewhere = 0;
        foreach (self::DISKS as [$table, $column]) {
            $elsewhere += DB::table($table)->whereNotNull($column)->where($column, '!=', 'public')->count();
        }
        if ($elsewhere > 0) {
            throw new RuntimeException("The addresses of before show the images of the disk \"public\" only, and {$elsewhere} rows name another disk. Move these images to the disk \"public\" first. Nothing is changed.");
        }
    }
}
