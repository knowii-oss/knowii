<?php

namespace App\Support\Plans;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Support\ByteSizes;

/**
 * Reads and checks the file of the plans of an instance (#1910, ADR 0090, SELF_HOSTING.md, "Plans"): JSON, written by the operator.
 * `deploy/plans.example.json` is an example. The code knows no plan and no community: every name and every number is in the file.
 *
 * - `plans`: from small to large. The first one is the plan of a community that has nothing else. Each plan has at least what the
 *   one before it has: the features, the rule `private` (a community can be private or by invitation) and the limits. A limit that
 *   is not named is no limit.
 * - `packs`: more of a limit, for a price. - `exempt`: the communities that have everything, each with a reason and an optional
 *   last day.
 *
 * The problems come all at once, each with its place in the file. The result holds plain arrays only: the configuration is cached.
 *
 * The JSON, read with at most MAX_DEPTH levels of arrays, each value narrowed where it is read:
 *
 * @phpstan-type Json1 scalar|null
 * @phpstan-type Json2 scalar|array<array-key, Json1>|null
 * @phpstan-type Json3 scalar|array<array-key, Json2>|null
 * @phpstan-type Json4 scalar|array<array-key, Json3>|null
 * @phpstan-type Prices array{currency: string, month: int, year: int}
 * @phpstan-type PlanRow array{key: string, name: string, features: list<string>, private: bool, limits: array<string, int|null>, prices: Prices|null}
 * @phpstan-type PackRow array{key: string, name: string, limit: string, adds: int, month: int, year: int}
 * @phpstan-type ExemptRow array{community: string, reason: string, until: string|null}
 * @phpstan-type PlansRow array{plans: list<PlanRow>, packs: list<PackRow>, exempt: list<ExemptRow>}
 */
final class PlansFile
{
    /**
     * An exemption, and a plan that is given by hand: everything that a plan can hold. So it is the key of no plan
     */
    public const string EVERYTHING = 'all';

    /**
     * No file: no plans
     */
    public const array NONE = ['plans' => [], 'packs' => [], 'exempt' => []];

    private const string KEY = '/^[a-z][a-z0-9_-]{0,63}$/D';

    /**
     * The levels of arrays: the object, a list, an entry of it, its features, limits or prices
     */
    private const int MAX_DEPTH = 4;

    private const int MAX_NAME_LENGTH = 60;

    /**
     * The key of each limit in the file, and the highest number that it takes. The storage is in gigabytes there
     */
    private const array LIMITS = [
        'members' => [KnowiiLimit::Members, 1_000_000_000],
        'team' => [KnowiiLimit::Team, 1_000_000],
        'spaces' => [KnowiiLimit::Spaces, Constants::MAX_SPACES_PER_COMMUNITY],
        'storage_gb' => [KnowiiLimit::Storage, 1_000_000],
    ];

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  int|null  $storageCeiling  COMMUNITY_STORAGE_GB, in bytes. Null: no ceiling
     */
    private function __construct(private readonly ?int $storageCeiling) {}

    /**
     * What config/plans.php holds: the plans of the file, and where it is. `$named` is PLANS_FILE. An empty one means the default
     * place, where no file means no plans. A file that the operator named and that is not there stops the start: a wrong path would
     * give everything to every community in silence.
     *
     * @return array{file: string, plans: list<PlanRow>, packs: list<PackRow>, exempt: list<ExemptRow>}
     *
     * @throws PlansFileRefused
     */
    public static function settings(string $named, string $default, ?int $storageCeiling): array
    {
        $named = trim($named);
        // A path without a root starts at the root of the application, whatever the folder of the process
        $file = $named === '' ? $default : (str_starts_with($named, '/') ? $named : base_path($named));

        return ['file' => $file, ...$named === '' && ! file_exists($file) ? self::NONE : self::read($file, $storageCeiling)];
    }

    /**
     * @return PlansRow
     *
     * @throws PlansFileRefused
     */
    public static function read(string $file, ?int $storageCeiling): array
    {
        $contents = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if ($contents === false) {
            throw new PlansFileRefused($file, ['There is no file that the application can read at this place']);
        }

        return self::parse($contents, $storageCeiling, $file);
    }

    /**
     * @return PlansRow
     *
     * @throws PlansFileRefused
     */
    public static function parse(string $json, ?int $storageCeiling = null, string $file = 'the file of plans'): array
    {
        $json = str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json;
        try {
            /** @var Json4 $data */
            $data = json_decode($json, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PlansFileRefused($file, [$e->getMessage().($e->getCode() === JSON_ERROR_DEPTH ? ': there is a list or an object in the place of a number or a text' : ', '.JsonMistake::place($json, $e->getCode()))]);
        }

        $reader = new self($storageCeiling);
        $read = $reader->all($data);
        if ($reader->problems !== []) {
            throw new PlansFileRefused($file, $reader->problems);
        }

        return $read;
    }

    /**
     * @param  Json4  $data
     * @return PlansRow
     */
    private function all(array|bool|float|int|string|null $data): array
    {
        $file = $this->object($data, 'The file', ['plans'], ['packs', 'exempt']);
        if ($file === null) {
            return self::NONE;
        }

        $plans = $this->plans($file['plans'] ?? null);

        return ['plans' => $plans, 'packs' => $this->packs($file['packs'] ?? []), 'exempt' => $this->exempt($file['exempt'] ?? [])];
    }

    /**
     * @param  Json3  $list
     * @return list<PlanRow>
     */
    private function plans(array|bool|float|int|string|null $list): array
    {
        $plans = [];
        $lastRight = null;
        foreach ($this->entries($list, 'plans') as $index => $entry) {
            $at = "plans[{$index}]";
            $problems = count($this->problems);
            $plan = $this->object($entry, $at, ['key', 'name', 'private', 'limits', 'features'], ['prices']);
            if ($plan === null) {
                continue;
            }
            $read = [
                'key' => $this->key($plan['key'] ?? null, "{$at}.key", array_column($plans, 'key')),
                'name' => $this->line($plan['name'] ?? null, "{$at}.name", self::MAX_NAME_LENGTH),
                'features' => $this->featuresOf($plan['features'] ?? null, "{$at}.features"),
                'private' => $this->yesOrNo($plan['private'] ?? null, "{$at}.private"),
                'limits' => $this->limits($plan['limits'] ?? null, "{$at}.limits"),
                'prices' => array_key_exists('prices', $plan) ? $this->prices($plan['prices'], "{$at}.prices") : null,
            ];
            if ($index === 0 && $read['prices'] !== null) {
                $this->problems[] = "{$at}.prices: the first plan has no price. Every community that has nothing else is on it";
            }
            // A plan with a mistake is not compared: a number that cannot be read is no number, and that would look like "no limit"
            if (count($this->problems) === $problems) {
                if ($lastRight !== null) {
                    $this->follows($lastRight, $read, $at);
                }
                $lastRight = $read;
            }
            $plans[] = $read;
        }
        if ($plans === [] && $this->problems === []) {
            $this->problems[] = 'plans: name one plan at least. Without a file, the instance has no plans';
        }
        if (count(array_unique(array_column(array_filter(array_column($plans, 'prices')), 'currency'))) > 1) {
            $this->problems[] = 'plans: all the prices are in one currency';
        }

        return $plans;
    }

    /**
     * Each plan has at least what the one before it has. So the larger one of two plans has everything of both
     *
     * @param  PlanRow  $before
     * @param  PlanRow  $plan
     */
    private function follows(array $before, array $plan, string $at): void
    {
        $order = '. The plans go from small to large, and each one has at least what the one before it has';
        $missing = array_diff($before['features'], $plan['features']);
        if ($missing !== []) {
            $this->problems[] = "{$at}.features: ".implode(', ', $missing)." of the plan \"{$before['name']}\" is not here{$order}";
        }
        if ($before['private'] && ! $plan['private']) {
            $this->problems[] = "{$at}.private: it is true in the plan \"{$before['name']}\"{$order}";
        }
        foreach (self::LIMITS as $name => [$limit]) {
            [$least, $most] = [$before['limits'][$limit->value] ?? null, $plan['limits'][$limit->value] ?? null];
            if ($most !== null && ($least === null || $most < $least)) {
                $this->problems[] = "{$at}.limits.{$name}: it is lower than in the plan \"{$before['name']}\"{$order}";
            }
        }
    }

    /**
     * The names of the features that a plan can have, in the order of the platform
     *
     * @return list<string>
     */
    public static function features(): array
    {
        return array_column(array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature->canBeInAPlan()), 'value');
    }

    /**
     * @param  Json2  $list
     * @return list<string>
     */
    private function featuresOf(array|bool|float|int|string|null $list, string $at): array
    {
        $known = self::features();
        if ($list === null) {
            return [];
        }
        if (! is_array($list) || ! array_is_list($list)) {
            $this->problems[] = "{$at}: write a list, for example [\"".implode('", "', array_slice($known, 0, 1)).'"], or [] for none';

            return [];
        }
        foreach ($list as $index => $name) {
            if (! in_array($name, $known, true)) {
                $this->problems[] = "{$at}[{$index}]: ".self::shown($name).' is no feature of a plan. The features are: '.implode(', ', $known);
            }
        }
        foreach (KnowiiFeature::cases() as $feature) {
            $needed = $feature->needs();
            if ($needed !== null && in_array($feature->value, $list, true) && ! in_array($needed->value, $list, true)) {
                $this->problems[] = "{$at}: {$feature->value} needs {$needed->value}";
            }
        }

        // In the order of the platform, each one once
        return array_values(array_filter($known, static fn (string $name): bool => in_array($name, $list, true)));
    }

    /**
     * @param  Json2  $limits
     * @return array<string, int|null>
     */
    private function limits(array|bool|float|int|string|null $limits, string $at): array
    {
        $read = array_fill_keys(array_column(KnowiiLimit::cases(), 'value'), null);
        // {} and [] are the same after the read: no limit at all
        $object = $limits === [] || $limits === null ? [] : $this->object($limits, $at, [], array_keys(self::LIMITS));
        foreach (self::LIMITS as $name => [$limit, $most]) {
            if ($object !== null && array_key_exists($name, $object)) {
                $read[$limit->value] = $this->amount($object[$name], "{$at}.{$name}", $limit, $most);
            }
        }

        return $read;
    }

    /**
     * A number of people or spaces, or bytes. Null: no number, and the problem is noted
     *
     * @param  Json1  $value
     */
    private function amount(bool|float|int|string|null $value, string $at, KnowiiLimit $limit, int $most): ?int
    {
        // The owner is one of the members
        $least = $limit === KnowiiLimit::Members ? 1 : 0;
        $isStorage = $limit === KnowiiLimit::Storage;
        // A storage of 0 is refused, as in COMMUNITY_STORAGE_GB: every community can have a file
        if ((! is_int($value) && ! ($isStorage && is_float($value))) || $value < $least || $value > $most || ($isStorage && (int) round($value * ByteSizes::GB) < 1)) {
            $this->problems[] = "{$at}: write a number ".($isStorage ? 'above 0, at most '.$most.', also with a decimal point,' : "from {$least} to {$most}").' or leave the line out for no limit';

            return null;
        }
        if (! $isStorage) {
            return (int) $value;
        }

        $bytes = (int) round($value * ByteSizes::GB);
        if ($this->storageCeiling !== null && $bytes > $this->storageCeiling) {
            $this->problems[] = "{$at}: it is more than COMMUNITY_STORAGE_GB, which is ".ByteSizes::limitInWords($this->storageCeiling).' here. That setting holds for every community of the instance';
        }

        return $bytes;
    }

    /**
     * @param  Json2  $prices
     * @return Prices|null
     */
    private function prices(array|bool|float|int|string|null $prices, string $at): ?array
    {
        $object = $this->object($prices, $at, ['currency', 'month', 'year'], []);
        if ($object === null) {
            return null;
        }
        $currency = $object['currency'] ?? null;
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $this->problems[] = "{$at}.currency: write its three capital letters, for example \"EUR\"";
            $currency = '';
        }

        return ['currency' => $currency, 'month' => $this->cents($object['month'] ?? null, "{$at}.month"), 'year' => $this->cents($object['year'] ?? null, "{$at}.year")];
    }

    /**
     * @param  Json3  $list
     * @return list<PackRow>
     */
    private function packs(array|bool|float|int|string|null $list): array
    {
        $packs = [];
        foreach ($this->entries($list, 'packs') as $index => $entry) {
            $at = "packs[{$index}]";
            $pack = $this->object($entry, $at, ['key', 'name', 'limit', 'adds', 'month', 'year'], []);
            if ($pack === null) {
                continue;
            }
            $limit = KnowiiLimit::tryFrom(is_string($pack['limit'] ?? null) ? $pack['limit'] : '');
            if ($limit !== KnowiiLimit::Spaces && $limit !== KnowiiLimit::Storage) {
                $this->problems[] = "{$at}.limit: a pack gives more \"spaces\" or more \"storage\"";
                $limit = KnowiiLimit::Spaces;
            }
            $adds = $pack['adds'] ?? null;
            if (! is_int($adds) || $adds < 1 || $adds > 1_000_000) {
                $this->problems[] = "{$at}.adds: write a whole number of 1 or more: spaces, or gigabytes";
                $adds = 1;
            }
            $packs[] = [
                'key' => $this->key($pack['key'] ?? null, "{$at}.key", array_column($packs, 'key')),
                'name' => $this->line($pack['name'] ?? null, "{$at}.name", self::MAX_NAME_LENGTH),
                'limit' => $limit->value,
                'adds' => $limit === KnowiiLimit::Storage ? $adds * ByteSizes::GB : $adds,
                'month' => $this->cents($pack['month'] ?? null, "{$at}.month"),
                'year' => $this->cents($pack['year'] ?? null, "{$at}.year"),
            ];
        }

        return $packs;
    }

    /**
     * @param  Json3  $list
     * @return list<ExemptRow>
     */
    private function exempt(array|bool|float|int|string|null $list): array
    {
        $exempt = [];
        foreach ($this->entries($list, 'exempt') as $index => $entry) {
            $at = "exempt[{$index}]";
            $one = $this->object($entry, $at, ['community', 'reason'], ['until']);
            if ($one === null) {
                continue;
            }
            $community = $one['community'] ?? null;
            if (! is_string($community) || preg_match(Constants::CUID_PATTERN, $community) !== 1) {
                $this->problems[] = "{$at}.community: write the cuid of the community. `php artisan plans:show <slug>` prints it";
                $community = '';
            } elseif (in_array($community, array_column($exempt, 'community'), true)) {
                $this->problems[] = "{$at}.community: this community is in the list already";
            }
            $until = $one['until'] ?? null;
            if ($until !== null && ! self::isDay($until)) {
                $this->problems[] = "{$at}.until: write the last day as 2027-06-30, or null for no last day";
                $until = null;
            }
            $exempt[] = ['community' => $community, 'reason' => $this->line($one['reason'] ?? null, "{$at}.reason", Constants::MAX_LENGTH_PLAN_REASON), 'until' => $until === null ? null : (string) $until];
        }

        return $exempt;
    }

    /**
     * Whether the value is a day of the calendar, written as 2027-06-30
     *
     * @param  Json2  $value
     */
    public static function isDay(array|bool|float|int|string|null $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]);
    }

    /**
     * The entries of a list, or nothing with its problem
     *
     * @param  Json3  $list
     * @return list<Json2>
     */
    private function entries(array|bool|float|int|string|null $list, string $at): array
    {
        if (is_array($list) && array_is_list($list)) {
            return $list;
        }
        if ($list !== null) {
            $this->problems[] = "{$at}: write a list";
        }

        return [];
    }

    /**
     * The object with its keys, or null with its problem. An unknown key is a problem, so that a typing mistake never takes a line
     * away in silence
     *
     * @template TValue of array<array-key, array<array-key, array<array-key, scalar|null>|scalar|null>|scalar|null>|scalar|null
     *
     * @param  array<array-key, TValue>|bool|float|int|string|null  $value
     * @param  list<string>  $required
     * @param  list<string>  $optional
     * @return array<array-key, TValue>|null
     */
    private function object(array|bool|float|int|string|null $value, string $at, array $required, array $optional): ?array
    {
        if (! is_array($value) || array_is_list($value)) {
            $this->problems[] = "{$at}: write an object, { \"".($required[0] ?? $optional[0]).'": ... }';

            return null;
        }
        foreach (array_diff(array_map(strval(...), array_keys($value)), $required, $optional) as $unknown) {
            $this->problems[] = "{$at}: ".self::shown($unknown).' is no key here. The keys are: '.implode(', ', [...$required, ...$optional]);
        }
        foreach ($required as $name) {
            if (($value[$name] ?? null) === null) {
                $this->problems[] = "{$at}: \"{$name}\" is missing";
            }
        }

        return $value;
    }

    /**
     * @param  Json2  $value
     * @param  list<string>  $taken
     */
    private function key(array|bool|float|int|string|null $value, string $at, array $taken): string
    {
        if (! is_string($value) || preg_match(self::KEY, $value) !== 1) {
            // A key that is missing has its problem already
            if ($value !== null) {
                $this->problems[] = "{$at}: write small letters, digits, \"-\" and \"_\", at most 64";
            }

            return '';
        }
        if ($value === self::EVERYTHING) {
            $this->problems[] = "{$at}: \"{$value}\" is the word for an exemption. Take another key";
        } elseif (in_array($value, $taken, true)) {
            $this->problems[] = "{$at}: \"{$value}\" is in the list already";
        }

        return $value;
    }

    /**
     * One line of text
     *
     * @param  Json2  $value
     */
    private function line(array|bool|float|int|string|null $value, string $at, int $most): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $most || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value) === 1) {
            $this->problems[] = "{$at}: write one line of text, at most {$most} characters";

            return '';
        }

        return trim($value);
    }

    /**
     * @param  Json2  $value
     */
    private function yesOrNo(array|bool|float|int|string|null $value, string $at): bool
    {
        if ($value !== null && ! is_bool($value)) {
            $this->problems[] = "{$at}: write true or false";
        }

        return $value === true;
    }

    /**
     * @param  Json2  $value
     */
    private function cents(array|bool|float|int|string|null $value, string $at): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if ($value !== null) {
            $this->problems[] = "{$at}: write the price in cents, without tax: 5900 for 59.00";
        }

        return 0;
    }

    /**
     * A value of the file in a text for the operator: short, on one line
     *
     * @param  Json2  $value
     */
    private static function shown(array|bool|float|int|string|null $value): string
    {
        return is_array($value) ? 'a list' : '"'.mb_strimwidth((string) preg_replace('/[\p{C}]/u', '?', is_bool($value) ? ($value ? 'true' : 'false') : (string) $value), 0, 64, '...').'"';
    }
}
