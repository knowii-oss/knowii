<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Support\Films\FilmSettings;
use App\Support\Plans\Plan;
use App\Support\Plans\Plans;
use App\Support\Rooms\RecorderSettings;
use App\Support\Rooms\RoomsSettings;
use InvalidArgumentException;

/**
 * Which features this instance has (#1908, ADR 0087): the one answer, for the pages, the API, the menus, the jobs, the mails and
 * the legal texts. No other code reads the setting (`FEATURES_OFF`, config/features.php).
 *
 * And how much a community can have (#1909): the one answer too, whatever sets the limit.
 *
 * A switch says what exists. It never says who reads a space: no policy and no reading rule asks this class.
 */
final class Features
{
    /**
     * Whether the feature is a part of this instance: this version has it, the operator did not switch it off, and the service that
     * it needs is set
     */
    public static function exists(KnowiiFeature $feature): bool
    {
        return $feature->isBuilt() && ! self::isSwitchedOff($feature) && self::isConfigured($feature);
    }

    /**
     * Whether this community has the feature: the instance has it, and the plan of the community (#1910) holds it. Without plans, what
     * the instance has. An action that makes something new asks it (an event in a live room, a stored film). What exists stays
     * readable, so nothing that reads asks it
     */
    public static function allows(Community $community, KnowiiFeature $feature): bool
    {
        return self::exists($feature) && (! $feature->canBeInAPlan() || ! self::exists(KnowiiFeature::Plans) || CommunityPlan::current($community)->has($feature));
    }

    /**
     * Whether this community can become private or "by invitation" (#1910): the rule `private` of its plan. One that is private stays private
     */
    public static function canBePrivate(Community $community): bool
    {
        return ! self::exists(KnowiiFeature::Plans) || CommunityPlan::current($community)->private;
    }

    /**
     * Whether the operator set the service that the feature needs (ADR 0092, point 7). A feature without a service has all it needs.
     * The tools of an operator ask this: the health check and the update of the media server
     */
    public static function isConfigured(KnowiiFeature $feature): bool
    {
        return match ($feature) {
            KnowiiFeature::Rooms => RoomsSettings::areSet(),
            // The recorder and the film maker, in the live rooms (#1939). A film of another tool cannot be stored yet
            KnowiiFeature::Recordings => RecorderSettings::areSet() && FilmSettings::areSet() && self::exists(KnowiiFeature::Rooms),
            // The file of the plans (#1910). Without one, a community has everything that is on
            KnowiiFeature::Plans => Plans::exist(),
            default => true,
        };
    }

    /**
     * The names of the features that exist here, in the order of the list. Everybody reads it, a visitor too. So it does not say
     * that the instance has plans (#1910): only the owner and the admins of a community read about them
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_values(array_map(
            static fn (KnowiiFeature $feature): string => $feature->value,
            array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature !== KnowiiFeature::Plans && self::exists($feature)),
        ));
    }

    /**
     * Whether the operator switched the feature off, or the one that it needs
     */
    public static function isSwitchedOff(KnowiiFeature $feature): bool
    {
        $needed = $feature->needs();

        return in_array($feature->value, config()->array('features.off'), true) || ($needed !== null && self::isSwitchedOff($needed));
    }

    /**
     * How much this community can have, or null: no limit. It is the number of the plan of the community (#1910). The storage is in
     * bytes: without a number in the plan, and without plans, it is the one of the settings of the instance (`COMMUNITY_STORAGE_GB`).
     * The personal communities of one account share theirs (`PERSONAL_STORAGE_GB`), and no plan limits them
     */
    public static function limit(Community $community, KnowiiLimit $limit): ?int
    {
        $isPersonal = $community->visibility === KnowiiCommunityVisibility::Personal;
        if (! $isPersonal && self::exists(KnowiiFeature::Plans)) {
            return self::limitOfPlan(CommunityPlan::current($community), $limit);
        }

        return $limit === KnowiiLimit::Storage ? self::storageSetting($isPersonal ? 'personal_storage_bytes' : 'storage_bytes') : null;
    }

    /**
     * Whether an action has to read the limit again under its lock. With plans, a community without a limit can get one while the action
     * waits. Without plans, only a setting of the instance limits it, and no request changes a setting
     */
    public static function limitCanChange(Community $community, KnowiiLimit $limit): bool
    {
        return self::limit($community, $limit) !== null || ($community->visibility !== KnowiiCommunityVisibility::Personal && self::exists(KnowiiFeature::Plans));
    }

    /**
     * How much a community on this plan can have, or null: no limit. For what a manager reads about the plans of the instance (#1910)
     */
    public static function limitOfPlan(Plan $plan, KnowiiLimit $limit): ?int
    {
        return $plan->limit($limit) ?? ($limit === KnowiiLimit::Storage ? self::storageSetting('storage_bytes') : null);
    }

    /**
     * @param  'storage_bytes'|'personal_storage_bytes'  $name
     */
    private static function storageSetting(string $name): ?int
    {
        $setting = config('communities.'.$name);

        return is_int($setting) ? $setting : null;
    }

    /**
     * The names of the setting: separated by commas, with or without spaces. An unknown name stops the start of the instance, so
     * that a typing mistake never leaves a feature on in silence
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function namesOff(string $setting): array
    {
        $names = array_values(array_unique(array_filter(array_map(trim(...), explode(',', $setting)), static fn (string $name): bool => $name !== '')));
        $known = array_column(KnowiiFeature::cases(), 'value');
        $unknown = array_diff($names, $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException('FEATURES_OFF holds an unknown feature: "'.implode('", "', $unknown).'". The features are: '.implode(', ', $known).'. See SELF_HOSTING.md, section "Features".');
        }

        return $names;
    }
}
