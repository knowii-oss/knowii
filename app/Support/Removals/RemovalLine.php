<?php

namespace App\Support\Removals;

use App\Constants;
use App\Enums\KnowiiRemoval;
use App\Enums\KnowiiReplayAnswer;
use App\Enums\KnowiiReplaysOfAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * One line of the list of removals (RemovalList): what went, and when. It has identifiers, a time and what the person chose, and never an
 * address, a name or a text.
 *
 * A line is only about what was there at its time. Nothing gets the identifier of an account, of a replay or of a request again, and a yes has
 * a time of its own (`at`). So a line can be done at each start, and the second time it finds nothing.
 */
final readonly class RemovalLine
{
    private const string TIME = 'Y-m-d\TH:i:s.v\Z';

    private const array ID = ['string', 'regex:'.Constants::CUID_PATTERN];

    public CarbonImmutable $at;

    /**
     * @param  list<string>  $communities  Of an account: the communities that went with it
     */
    private function __construct(
        public KnowiiRemoval $kind,
        CarbonInterface $at,
        public string $id,
        public string $event = '',
        public bool $isByTeam = false,
        public bool $isWithContent = false,
        public ?KnowiiReplaysOfAccount $replays = null,
        public array $communities = [],
        public ?KnowiiReplayAnswer $answer = null,
    ) {
        // As the file and the database have it, so that the name of the file stays the same
        $this->at = CarbonImmutable::instance($at)->utc()->startOfMillisecond();
    }

    /**
     * @param  ?KnowiiReplaysOfAccount  $replays  Null: nobody asked, because the person was in no replay
     * @param  list<string>  $communities
     */
    public static function account(string $person, bool $isWithContent, ?KnowiiReplaysOfAccount $replays, array $communities): self
    {
        return new self(KnowiiRemoval::Account, now(), $person, isWithContent: $isWithContent, replays: $replays, communities: $communities);
    }

    /**
     * @param  CarbonInterface  $at  No yes of before counts any more
     */
    public static function person(string $person, string $event, CarbonInterface $at, bool $isByTeam): self
    {
        return new self(KnowiiRemoval::Person, $at, $person, $event, isByTeam: $isByTeam);
    }

    public static function replay(string $replay): self
    {
        return new self(KnowiiRemoval::Replay, now(), $replay);
    }

    public static function request(string $request, KnowiiReplayAnswer $answer): self
    {
        return new self(KnowiiRemoval::Request, now(), $request, answer: $answer);
    }

    /**
     * The name of its file. A person can go out of one event twice, with another yes in between
     */
    public function name(): string
    {
        return $this->kind->value.'-'.$this->id.($this->kind === KnowiiRemoval::Person ? "-{$this->event}-{$this->at->getTimestampMs()}" : '').'.json';
    }

    public function json(): string
    {
        return json_encode(['kind' => $this->kind, 'at' => $this->at->format(self::TIME), 'id' => $this->id, ...match ($this->kind) {
            KnowiiRemoval::Account => ['with_content' => $this->isWithContent, 'replays' => $this->replays, 'communities' => $this->communities],
            KnowiiRemoval::Person => ['event' => $this->event, 'by_team' => $this->isByTeam],
            KnowiiRemoval::Replay => [],
            KnowiiRemoval::Request => ['answer' => $this->answer],
        }], JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return ?self Null: nobody can say what this line is about
     */
    public static function read(string $json): ?self
    {
        $line = json_decode($json, true);
        $check = Validator::make(is_array($line) ? $line : [], [
            'kind' => ['required', 'string', Rule::enum(KnowiiRemoval::class)],
            'at' => ['required', 'string', 'date_format:'.self::TIME],
            'id' => ['required', ...self::ID],
            'event' => ['required_if:kind,person', ...self::ID],
            'by_team' => ['required_if:kind,person', 'boolean:strict'],
            'with_content' => ['required_if:kind,account', 'boolean:strict'],
            'replays' => ['nullable', 'string', Rule::enum(KnowiiReplaysOfAccount::class)],
            'communities' => ['present_if:kind,account', 'array', 'list'],
            'communities.*' => self::ID,
            'answer' => ['required_if:kind,request', 'string', Rule::enum(KnowiiReplayAnswer::class)],
        ]);
        if ($check->fails()) {
            return null;
        }
        /** @var array{kind: string, at: string, id: string, event?: string, by_team?: bool, with_content?: bool, replays?: ?string, communities?: list<string>, answer?: string} $line */
        $line = $check->validated();

        return new self(
            KnowiiRemoval::from($line['kind']), CarbonImmutable::parse($line['at']), $line['id'], $line['event'] ?? '', $line['by_team'] ?? false, $line['with_content'] ?? false,
            KnowiiReplaysOfAccount::tryFrom($line['replays'] ?? ''), $line['communities'] ?? [], KnowiiReplayAnswer::tryFrom($line['answer'] ?? ''),
        );
    }
}
