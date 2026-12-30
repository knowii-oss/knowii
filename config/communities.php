<?php

use App\Support\StorageLimits;

/*
 * Reserved community names (#1340, ADR 0036). The name of a shared community is unique and first come, first served
 * (ADR 0033): without a reserved list, anyone could take "Support" or the name of the platform before its
 * administrators do.
 */

$list = static fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));

return [
    // Names that members could take for the platform itself or for its team. A name is compared like ADR 0033
    // compares names: whatever the case, and by the address (slug) that it gives.
    'reserved_names' => [
        'Admin',
        'Admins',
        'Administrator',
        'Administrators',
        'Moderator',
        'Moderators',
        'Staff',
        'Team',
        'Support',
        'Help',
        'Official',
        'Security',
        'System',
        'Knowii',
        'Knowii Community',
        'Knowii Platform',
        'Knowii Team',
        'Knowii Support',
        'Knowii Official',
        // The pages of a person (PAGE_NAMES, page-names.ts): a community with one of these names would share the title of its tab
        'Home',
        'Account settings',
        'Notification settings',
        'Notifications',
        'API tokens',
        'Your events',
        'Your programs',
        'Your reports',
        'Contact us',
    ],

    // More names for this instance (your brand, your products), separated by commas
    'extra_reserved_names' => $list((string) env('COMMUNITY_RESERVED_NAMES', '')),

    // Email addresses of the accounts that can use a reserved name (the administrators of the instance), separated
    // by commas. The address of the account must be verified.
    'reserved_names_owners' => array_map('mb_strtolower', $list((string) env('COMMUNITY_RESERVED_NAMES_OWNERS', ''))),

    // The most shared communities that one account owns (ADR 0077). Only an explicit 0 means no limit: an absent, empty or
    // wrong value gives the default, 10 (App\Support\OwnedCommunities::max() reads it). Personal communities do not
    // count, and the accounts of `reserved_names_owners` have no limit
    'max_owned' => env('COMMUNITY_MAX_OWNED'),

    // How much the files of one shared community can take, and the files of all the personal communities of one account
    // together, in bytes (ADR 0089). The settings are in gigabytes. Without a value there is no limit
    'storage_bytes' => StorageLimits::bytes('COMMUNITY_STORAGE_GB', env('COMMUNITY_STORAGE_GB')),
    'personal_storage_bytes' => StorageLimits::bytes('PERSONAL_STORAGE_GB', env('PERSONAL_STORAGE_GB')),
];
