<?php

namespace App\Support\Plans;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;

/**
 * One plan of the file of the instance (#1910, ADR 0090), or everything that a plan can hold: an exemption
 *
 * @phpstan-import-type PlanRow from PlansFile
 * @phpstan-import-type Prices from PlansFile
 */
final readonly class Plan
{
    /**
     * @param  list<string>  $features
     * @param  array<string, int|null>  $limits
     * @param  Prices|null  $prices
     * @param  int  $size  The place in the order from small to large
     */
    private function __construct(
        public string $key,
        public string $name,
        public array $features,
        public bool $private,
        private array $limits,
        public ?array $prices,
        public int $size,
    ) {}

    /**
     * @param  PlanRow  $row
     */
    public static function of(array $row, int $size): self
    {
        return new self($row['key'], $row['name'], $row['features'], $row['private'], $row['limits'], $row['prices'], $size);
    }

    /**
     * An exemption: every feature that a plan can have, the rule `private` and no limit. It is larger than every plan
     */
    public static function everything(): self
    {
        return new self(PlansFile::EVERYTHING, __('Everything'), PlansFile::features(), true, [], null, PHP_INT_MAX);
    }

    public function isEverything(): bool
    {
        return $this->key === PlansFile::EVERYTHING;
    }

    public function has(KnowiiFeature $feature): bool
    {
        return in_array($feature->value, $this->features, true);
    }

    /**
     * The number, or null: the plan names none
     */
    public function limit(KnowiiLimit $limit): ?int
    {
        return $this->limits[$limit->value] ?? null;
    }

    /**
     * Whether it has every feature of the other one, and its rule `private`. The numbers do not count: a community that is over a
     * number keeps what it has
     */
    public function hasAllOf(self $other): bool
    {
        return array_diff($other->features, $this->features) === [] && ($this->private || ! $other->private);
    }

    /**
     * The larger one of the two: it has at least what both have
     */
    public function orLarger(?self $other): self
    {
        return $other !== null && $other->size > $this->size ? $other : $this;
    }
}
