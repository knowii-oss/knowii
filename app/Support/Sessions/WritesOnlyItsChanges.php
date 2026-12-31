<?php

namespace App\Support\Sessions;

use Illuminate\Support\Arr;
use stdClass;

/**
 * A request writes in the session only what it changed. Many requests of one browser run at the same time, each with a copy of the
 * session from its start. At its end, a request puts its own changes on the session as it is stored at that moment, so a value that
 * another request wrote or removed meanwhile stays as that request left it. For a key that both changed, the last one to write wins, and
 * a request removes only the value that it read.
 *
 * It is used in a Store of the framework, with the handler SharedSessionHandler.
 *
 * @phpstan-type SessionValues array<array-key, mixed>
 */
trait WritesOnlyItsChanges
{
    private const array FLASH_LISTS = ['_flash.old', '_flash.new'];

    /**
     * The session as it was stored when this request read it
     *
     * @var SessionValues
     */
    private array $stored = [];

    /**
     * The id of the session of $stored, or null when this request writes the whole session: it emptied it
     */
    private ?string $storedId = null;

    /**
     * The keys that this request wrote or removed
     *
     * @var array<string, true>
     */
    private array $touched = [];

    public function save(): void
    {
        $handler = $this->handler;
        if (! $handler instanceof SharedSessionHandler) {
            parent::save();

            return;
        }

        // The framework builds and writes the session while no other request can write it: see prepareErrorBagForSerialization()
        $handler->alone($this->getId(), function (): void {
            parent::save();
        });
        $this->stored = $this->attributes;
        $this->storedId = $this->getId();
        $this->touched = [];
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
        $this->storedId = null;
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
        // What was put in the session before its start is a change of this request
        foreach (array_keys($this->attributes) as $key) {
            $this->touch($key);
        }

        return $this->stored = parent::readFromHandler();
    }

    /**
     * The last step of the framework before it writes the session
     */
    protected function prepareErrorBagForSerialization(): void
    {
        parent::prepareErrorBagForSerialization();

        // A new id is a session of its own (a sign-in, a sign-out), and nobody else has it yet
        if ($this->handler instanceof SharedSessionHandler && $this->storedId === $this->getId()) {
            $this->attributes = $this->onTopOf(parent::readFromHandler());
        }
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
        foreach (array_diff(array_keys($this->touched), self::FLASH_LISTS) as $key) {
            $before = Arr::get($this->stored, $key, $nothing);
            $mine = Arr::get($this->attributes, $key, $nothing);
            if ($mine === $before) {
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
