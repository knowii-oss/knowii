<?php

namespace App\Enums;

use App\Support\Features;

/**
 * The features that an instance can switch off (#1908, ADR 0087). The names are all here from the start, so an operator can
 * switch off a part before the release that brings it. `App\Support\Features` says which ones an instance has.
 *
 * WARNING: aligned with INSTANCE_FEATURES (instance-feature.schema.ts) and with the table "Features" of SELF_HOSTING.md
 */
enum KnowiiFeature: string
{
    case Programs = 'programs';
    case Cohorts = 'cohorts';
    case Payments = 'payments';
    case Plans = 'plans';
    case CommunityList = 'community_list';
    case Rooms = 'rooms';
    case Recordings = 'recordings';
    case CustomDomain = 'custom_domain';
    case Branding = 'branding';

    /**
     * The feature that this one is a part of: it is off with it
     */
    public function needs(): ?self
    {
        return match ($this) {
            self::Cohorts => self::Programs,
            default => null,
        };
    }

    /**
     * Whether this version of the platform has the feature. The first slice of a feature adds its name here, and its parts to
     * FeatureParts. Read it with Features::exists()
     *
     * @see Features::exists()
     */
    public function isBuilt(): bool
    {
        return in_array($this, [self::Programs, self::Cohorts, self::Plans, self::Rooms, self::Recordings], true);
    }

    /**
     * Whether a plan of a community can have it (#1910, ADR 0090). The plans themselves and the list of the communities are the
     * instance's own
     */
    public function canBeInAPlan(): bool
    {
        return ! in_array($this, [self::Plans, self::CommunityList], true);
    }
}
