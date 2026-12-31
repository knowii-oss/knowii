<?php

namespace App\Support\Sessions;

use App\Http\Controllers\Inertia\OpenIdConnectController;
use App\Http\Middleware\EndOutdatedSessions;
use Illuminate\Support\Arr;
use stdClass;

/**
 * A request writes in the session only what it changed. Many requests of one browser run at the same time, each with a copy of the
 * session from its start. At its end, a request puts its own changes on the session as it is stored at that moment, so a value that
 * another request wrote or removed meanwhile stays as that request left it. For a key that both changed, the last one to write wins, and
 * a request removes only the value that it read. A value for the next page (flash(), keep(), reflash()) waits for that page, also when
 * another page took the same words away meanwhile.
 *
 * It is used in a Store of the framework that is a SharedSession, with the handler SharedSessionHandler.
 *
 * @phpstan-type SessionValues array<array-key, mixed>
 */
trait WritesOnlyItsChanges
{
    private const array FLASH_LISTS = ['_flash.old', '_flash.new'];

    /**
     * What the session keeps between two steps of a sign-in: before the second factor, and while the person is at the provider
     */
    private const array SIGN_IN_STEPS = ['login.id', OpenIdConnectController::SESSION_KEY];

    /**
     * The session as it was stored when this request read it
     *
     * @var SessionValues
     */
    private array $stored = [];

    /**
     * The id of the session of $stored
     */
    private ?string $storedId = null;

    /**
     * Whether the database had a session with this id when this request read it
     */
    private bool $wasStored = false;

    /**
     * Whether this request emptied the session: it then writes all of it
     */
    private bool $isEmptied = false;

    private bool $wasReplaced = false;

    private bool $isSavingNow = false;

    /**
     * The keys that this request wrote or removed
     *
     * @var array<string, true>
     */
    private array $touched = [];

    /**
     * The session as it is stored while this request writes, or null when this request writes all of it
     *
     * @var SessionValues|null
     */
    private ?array $now = null;

    public function wasReplaced(): bool
    {
        return $this->wasReplaced;
    }

    public function isReplacedNow(): bool
    {
        $handler = $this->handler;

        return $handler instanceof SharedSessionHandler && $this->wasStored && $this->isGone($handler, parent::readFromHandler());
    }

    public function versionNow(): int
    {
        $version = parent::readFromHandler()[EndOutdatedSessions::SESSION_KEY] ?? 0;

        return is_numeric($version) ? (int) $version : 0;
    }

    public function signsIn(): bool
    {
        return self::accountOf($this->attributes) !== null || Arr::hasAny($this->attributes, self::SIGN_IN_STEPS);
    }

    public function save(): void
    {
        $handler = $this->handler;
        if (! $handler instanceof SharedSessionHandler) {
            parent::save();

            return;
        }

        // A new id is a session of its own (a sign-in, a sign-out), and nobody else has it yet
        $isSame = $this->storedId === $this->getId();
        // The framework builds and writes the session while no other request can write it: see prepareErrorBagForSerialization()
        $handler->alone($this->getId(), $isSame && $this->stored !== [], ! $isSame || ! $this->wasStored, function () use ($isSame, $handler): void {
            $now = $isSame ? parent::readFromHandler() : null;
            $this->wasReplaced = $now !== null && $this->isGone($handler, $now);
            if ($this->wasReplaced) {
                $this->started = false;

                return;
            }
            $this->now = $this->isEmptied ? null : $now;
            parent::save();
            $this->stored = $this->attributes;
            $this->storedId = $this->getId();
            $this->wasStored = true;
            $this->isEmptied = false;
            $this->touched = [];
        });
        $this->now = null;
    }

    public function saveNow(): void
    {
        $this->isSavingNow = true;
        try {
            $this->save();
        } finally {
            $this->isSavingNow = false;
        }
        $this->marshalErrorBag();
        $this->started = true;
    }

    /**
     * A message for the next page has one more page to wait at the end of the request only
     */
    public function ageFlashData(): void
    {
        if (! $this->isSavingNow) {
            parent::ageFlashData();
        }
    }

    /**
     * @param  \UnitEnum|string|SessionValues  $key
     */
    public function put($key, $value = null): void
    {
        foreach (is_array($key) ? array_keys($key) : [$key] as $name) {
            $this->touch($name);
        }
        parent::put($key, $value);
    }

    public function pull($key, $default = null)
    {
        $this->touch($key);

        return parent::pull($key, $default);
    }

    public function remove($key)
    {
        $this->touch($key);

        return parent::remove($key);
    }

    /**
     * @param  \UnitEnum|string|list<\UnitEnum|string>  $keys
     */
    public function forget($keys): void
    {
        foreach (is_array($keys) ? $keys : [$keys] as $key) {
            $this->touch($key);
        }
        parent::forget($keys);
    }

    public function flush(): void
    {
        $this->isEmptied = true;
        parent::flush();
    }

    /**
     * What the handler has for this session: the framework calls it at the start of the request
     *
     * @return SessionValues
     */
    protected function readFromHandler(): array
    {
        $this->storedId = $this->getId();
        $this->isEmptied = false;
        // What was put in the session before its start is a change of this request
        foreach (array_keys($this->attributes) as $key) {
            $this->touch($key);
        }

        $this->stored = parent::readFromHandler();
        $this->wasStored = $this->handler instanceof SharedSessionHandler && $this->handler->found();

        return $this->stored;
    }

    /**
     * The last step of the framework before it writes the session
     */
    protected function prepareErrorBagForSerialization(): void
    {
        parent::prepareErrorBagForSerialization();

        if ($this->now !== null) {
            $this->attributes = $this->onTopOf($this->now);
        }
    }

    /**
     * Whether the session that this request read is gone: its id was replaced or deleted, its sign-in ended, or this request emptied it
     * and it got a new version meanwhile (EndOutdatedSessions)
     *
     * @param  SessionValues  $now
     */
    private function isGone(SharedSessionHandler $handler, array $now): bool
    {
        $version = EndOutdatedSessions::SESSION_KEY;

        return ! $handler->found() || $handler->foundReplaced() || $this->isOver($now)
            // The check of the password empties a session that it read before the change of another request
            || ($this->isEmptied && ($now[$version] ?? null) !== ($this->stored[$version] ?? null));
    }

    /**
     * Whether the sign-in of the session that this request read ended. This request then writes nothing, also when a new session has the
     * same id by now: a browser can send the old id once more
     *
     * @param  SessionValues  $now
     */
    private function isOver(array $now): bool
    {
        $account = self::accountOf($this->stored);

        return $account !== null && self::accountOf($now) !== $account;
    }

    /**
     * The account that the guard of the pages keeps in the session (SessionGuard::getName()), or null
     *
     * @param  SessionValues  $session
     */
    private static function accountOf(array $session): int|string|null
    {
        foreach ($session as $key => $value) {
            if (str_starts_with((string) $key, 'login_web_')) {
                return is_int($value) || is_string($value) ? $value : null;
            }
        }

        return null;
    }

    /**
     * The session of now, with the changes of this request
     *
     * @param  SessionValues  $now
     * @return SessionValues
     */
    private function onTopOf(array $now): array
    {
        $nothing = new stdClass;
        $session = $now;
        $forTheNextPage = array_filter((array) Arr::get($this->attributes, '_flash.old', []), is_string(...));
        foreach (array_diff(array_unique([...array_keys($this->touched), ...$forTheNextPage]), self::FLASH_LISTS) as $key) {
            $before = Arr::get($this->stored, $key, $nothing);
            $mine = Arr::get($this->attributes, $key, $nothing);
            // The same words once more are a message of their own, and a kept one goes back only when another page took it
            $isForTheNextPage = in_array($key, $forTheNextPage, true) && (isset($this->touched[$key]) || ! Arr::has($now, $key));
            if ($mine === $before && ! $isForTheNextPage) {
                continue;
            }
            if ($mine !== $nothing) {
                Arr::set($session, $key, $mine);
            } elseif (Arr::get($now, $key, $nothing) === $before) {
                Arr::forget($session, $key);
            }
        }

        // The values for one request only: each one that is still there stays in a list, so that a later request removes it
        foreach (self::FLASH_LISTS as $list) {
            $keys = array_filter([...(array) Arr::get($this->attributes, $list, []), ...(array) Arr::get($now, $list, [])], is_string(...));
            $keys = array_filter($keys, static fn (string $key): bool => Arr::has($session, $key));
            Arr::set($session, $list, array_values(array_unique($keys)));
        }

        return $session;
    }

    private function touch(\UnitEnum|int|string $key): void
    {
        $name = match (true) {
            $key instanceof \BackedEnum => $key->value,
            $key instanceof \UnitEnum => $key->name,
            default => $key,
        };
        $this->touched[(string) $name] = true;
    }
}
