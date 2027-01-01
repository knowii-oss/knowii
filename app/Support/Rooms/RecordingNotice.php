<?php

namespace App\Support\Rooms;

use App\Support\Retention;

/**
 * What a person reads before they say yes to a recording (#1939, rooms design 3.2 and 7.2). The words are here, with their version: a page
 * or a program shows them and sends the version back with the yes, so a yes to other words counts for nothing.
 *
 * WARNING: other words need another number (tests/Unit/RecordingNoticeTest.php). The privacy policy says the same.
 *
 * The title alone follows the moment: a recording runs, the host plans one, or none of both. They have one version, because a person says yes to what is
 * stored, who sees it, how long it stays and how they take it back, and all of that is the same. The mark in the room says if it runs.
 */
final class RecordingNotice
{
    private const int NUMBER = 2;

    /**
     * The number of the words, and the days that they promise
     */
    public static function version(): string
    {
        return self::NUMBER.'-'.Retention::recordingPartsDays();
    }

    /**
     * @param  bool  $isRunning  A recording runs, or begins now
     * @param  bool  $isPlanned  The event plans a replay, and the team did not say "Not this time"
     * @return array{version: string, title: string, what: string, texts: list<string>, no: string}
     */
    public static function words(bool $isRunning = true, bool $isPlanned = false): array
    {
        $days = Retention::recordingPartsDays();

        return [
            'version' => self::version(),
            'title' => match (true) {
                $isRunning => 'This session is recorded:',
                $isPlanned => 'The host plans to record this session:',
                default => 'A recording of this session holds:',
            },
            'what' => 'the voices, cameras and shared screens of the people who say yes.',
            'texts' => [
                'Why: so that members who could not come can watch it.',
                'The members who can open this event can watch the replay. Members who join later can watch it too. The host and the team of the community can also download it. The replay stays until the host deletes it, or until a person takes themselves out and we cannot make it again. The raw files go after '.($days === 1 ? '1 day' : "{$days} days").' at most.',
                'You can stop at any time. You can take yourself out later, under the replay or in your profile. When we cannot make it again without you, for example because the raw files are gone, the whole replay goes.',
            ],
            'no' => 'If you say no, you can speak and show your camera as always, and the recording leaves you out. When somebody uses loudspeakers, their microphone can pick up your voice.',
        ];
    }
}
