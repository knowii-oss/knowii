<?php

namespace App\Console\Commands;

use App\Contracts\Search\BuildsSearch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Writes the words of the search that are missing or that older rules made (#123, ADR 0099). The scheduler runs it each hour. A run
 * can stop at any moment: the next one goes on.
 */
#[Signature('search:build')]
#[Description('Write the words of the search that are missing')]
class SearchBuildCommand extends Command
{
    public function handle(BuildsSearch $builder): int
    {
        $result = $builder->build();
        if ($result === null) {
            $this->line('Another run is at work.');

            return self::SUCCESS;
        }

        $this->table(['Words written for', 'Count'], [['Accounts', $result['accounts']], ['Texts', $result['texts']]]);
        if ($result['removed'] > 0) {
            $this->line("Words of texts that are gone, taken away: {$result['removed']}");
        }
        $this->line($result['isComplete']
            ? 'Every account and every text has its words.'
            : 'Some accounts or texts are in use now. The next run writes their words.');

        return self::SUCCESS;
    }
}
