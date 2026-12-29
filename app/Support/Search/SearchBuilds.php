<?php

namespace App\Support\Search;

use Illuminate\Support\Facades\DB;

/**
 * Which parts of the search are complete (`search_builds`, #123, ADR 0099): every row of a complete part has its words, by the rules
 * of now. `search:build` writes it.
 */
final class SearchBuilds
{
    /**
     * The names of the accounts (`users.name_words`)
     */
    public const string MEMBERS = 'members';

    /**
     * The posts, the lessons, the pages and the comments (`search_entries`)
     */
    public const string TEXTS = 'texts';

    public static function isComplete(string $part): bool
    {
        return DB::table('search_builds')->where('part', $part)->where('version', SearchText::VERSION)->exists();
    }

    public static function complete(string $part): void
    {
        DB::table('search_builds')->upsert(['part' => $part, 'version' => SearchText::VERSION, 'completed_at' => now()], ['part'], ['version', 'completed_at']);
    }
}
