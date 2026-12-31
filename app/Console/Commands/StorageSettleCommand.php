<?php

namespace App\Console\Commands;

use App\Contracts\Files\SettlesFiles;
use App\Models\LooseFile;
use App\Support\ExportFolder;
use App\Support\Files\LooseFiles;
use App\Support\Files\StoredFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The end of each delete, every minute (#1943, ADR 0100), and of each export that stopped before its end. It prints one line, with numbers only.
 */
#[Signature('storage:settle {--forget= : A deleted file that its disk never gives up, as app:health names it (place:path), or a place with all of them: nobody asks for them again}')]
#[Description('Delete the files of deleted content that their place could not delete yet')]
class StorageSettleCommand extends Command
{
    public function handle(SettlesFiles $settles): int
    {
        $forget = $this->option('forget');
        // Without a value it is no normal run: the operator wanted to name something
        if ($forget !== null || $this->input->hasParameterOption('--forget', true)) {
            return $this->forget((string) $forget);
        }
        $result = $settles->settle();

        $this->line("Deleted: {$result['gone']} files or folders, and {$result['pages']} web pages that no community shares. Still to go: {$result['waiting']}.");
        // The scheduler shares the folder of the exports with every process of the application
        rescue(ExportFolder::deleteStopped(...));

        return self::SUCCESS;
    }

    /**
     * For an operator whose disk died, or only gives its files to read: the lines go, and the files stay as they are. A file that a row names
     * at another place keeps its line: this copy can be the only good one
     */
    private function forget(string $what): int
    {
        $parts = explode(':', $what, 2);
        [$place, $path] = [$parts[0], $parts[1] ?? null];
        $lines = LooseFile::query()->stillThere()->where('place', $place);
        $isWhole = $path === null && LooseFiles::isOpen($place);
        if ($path !== null) {
            $lines->where('path', $path);
        } elseif ($isWhole) {
            // The disk refused none of the other ones: they go by themselves
            $lines->where('tries', '>', 0);
        }
        // Only these: people can delete more until the answer comes
        /** @var array<int, string> $waiting */
        $waiting = $lines->pluck('path', 'id')->all();
        $named = [];
        foreach (array_chunk($waiting, 1000) as $some) {
            $named += StoredFiles::placesOf($some);
        }
        $needed = array_filter($waiting, static fn (string $path): bool => isset($named[$path]));
        if ($needed !== []) {
            $this->warn(number_format(count($needed)).(count($needed) === 1 ? ' file stays' : ' files stay').' in the list, for example '.array_first($needed).': the database names it, and this copy can be the only good one. Do not delete it. php artisan app:health says what to do.');
        }
        $ids = array_keys(array_diff_key($waiting, $needed));
        $count = count($ids);
        if ($count === 0) {
            $this->error("No deleted file waits at {$what}. php artisan app:health names the ones that wait, as place:path.".($isWhole ? ' What the disk did not refuse goes by itself.' : ''));

            return self::FAILURE;
        }
        $this->warn(number_format($count).($count === 1 ? ' deleted file or folder waits' : ' deleted files or folders wait')." at {$what}. People deleted this content. Nothing here deletes it from the disk: delete it by hand, or destroy the disk.");
        if (! $this->confirm('Stop asking the disk for it?')) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }
        foreach (array_chunk($ids, 1000) as $some) {
            LooseFile::inOrder(LooseFile::query()->stillThere()->whereKey($some))->delete();
        }
        Log::warning('An operator said that nobody asks for these deleted files again', ['which' => $what, 'files' => $count]);
        $this->info('Nobody asks for it again.');

        return self::SUCCESS;
    }
}
