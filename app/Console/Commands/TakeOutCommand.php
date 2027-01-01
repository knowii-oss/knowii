<?php

namespace App\Console\Commands;

use App\Contracts\Events\TakesPeopleOut;
use App\Models\User;
use App\Support\Rooms\OwnRecording;
use App\Support\Rooms\OwnRecordings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * "Take me out" for a person who wrote to the operator (#1941, ADR 0104, point 8). Without `--event` it shows the events where this account
 * said yes to a recording, and changes nothing.
 */
#[Signature('replays:take-out {email : The address of the account of the person} {--event=* : The id of an event of this list. More than one is possible} {--all : Every event of this list}')]
#[Description('Take a person who asked you out of the recordings and the replay of an event')]
class TakeOutCommand extends Command
{
    public function handle(TakesPeopleOut $takesOut): int
    {
        $person = User::query()->whereRaw('lower(email) = lower(?)', [trim((string) $this->argument('email'))])->first();
        if ($person === null) {
            $this->error('No account has this address.');

            return self::FAILURE;
        }
        $said = self::recordingsOf($person);
        /** @var list<string> $wanted */
        $wanted = $this->option('all') === true ? array_keys($said) : $this->option('event');
        $unknown = array_diff($wanted, array_keys($said));
        if ($unknown !== []) {
            $this->error('This account said yes to no recording of these events, so nothing was changed: '.OutputFormatter::escape(implode(', ', $unknown)));

            return self::FAILURE;
        }
        foreach ($wanted as $event) {
            $takesOut->takeOutFor($person, $said[$event]->event);
        }

        $this->table(['Event', 'Date', 'Title', 'State'], array_map(static fn (OwnRecording $one): array => [
            $one->event->cuid, $one->event->starts_at->toDateString(), OutputFormatter::escape($one->event->title), match (true) {
                $one->goesAt !== null => 'Out. The film is deleted on '.$one->goesAt->toDateString(),
                $one->takenOutAt !== null => 'Out',
                $one->isInReplay => 'In the replay',
                $one->isInNewer => 'In a newer replay, which is not published',
                default => 'Recorded, and in no replay',
            },
        ], array_values($wanted === [] ? $said : array_intersect_key(self::recordingsOf($person), array_flip($wanted)))));
        if ($wanted === [] && $said !== []) {
            $this->line('Nothing was changed. Be sure that this person asked you. Then name the events with --event=<id>, or all of them with --all.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, OwnRecording> By the event
     */
    private static function recordingsOf(User $person): array
    {
        $said = array_filter(OwnRecordings::load($person, OwnRecordings::query($person)->get()), static fn (OwnRecording $one): bool => $one->agreedAt !== null);

        return array_combine(array_map(static fn (OwnRecording $one): string => $one->event->cuid, $said), $said);
    }
}
