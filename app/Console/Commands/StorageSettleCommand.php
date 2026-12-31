<?php

namespace App\Console\Commands;

use App\Contracts\Files\SettlesFiles;
use App\Models\LooseFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The end of each delete, every minute (#1943, ADR 0100). It prints one line, with numbers only.
 */
#[Signature('storage:settle {--forget= : A deleted file that its disk never gives up, as app:health names it (place:path), or a place with all of them: nobody asks for them again}')]
#[Description('Delete the files of deleted content that their place could not delete yet')]
class StorageSettleCommand extends Command
{
    public function handle(SettlesFiles $settles): int
    {
        $forget = $this->option('forget');
        if ($forget !== null) {
            return $this->forget($forget);
        }
        $result = $settles->settle();

        $this->line("Deleted: {$result['gone']} files or folders, and {$result['pages']} web pages that no community shares. Still to go: {$result['waiting']}.");

        return self::SUCCESS;
    }

    /**
     * For an operator whose disk died, or only gives its files to read: the lines go, and the files stay as they are
     */
    private function forget(string $what): int
    {
        [$place, $path] = [...explode(':', $what, 2), null];
        $lines = LooseFile::query()->stillThere()->where('place', $place);
        if ($path !== null) {
            $lines->where('path', $path);
        }
        // Only these: people can delete more until the answer comes
        $ids = $lines->pluck('id');
        $count = $ids->count();
        if ($count === 0) {
            $this->error("No deleted file waits at {$what}. php artisan app:health names the ones that wait, as place:path.");

            return self::FAILURE;
        }
        $this->warn(number_format($count).($count === 1 ? ' deleted file or folder waits' : ' deleted files or folders wait')." at {$what}. People deleted this content. Nothing here deletes it from the disk: delete it by hand, or destroy the disk.");
        if (! $this->confirm('Stop asking the disk for it?')) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }
        foreach ($ids->chunk(1000) as $some) {
            LooseFile::inOrder(LooseFile::query()->stillThere()->whereKey($some))->delete();
        }
        Log::warning('An operator said that nobody asks for these deleted files again', ['which' => $what, 'files' => $count]);
        $this->info('Nobody asks for it again.');

        return self::SUCCESS;
    }
}
