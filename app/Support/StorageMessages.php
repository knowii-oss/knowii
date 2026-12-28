<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\StorageFullException;
use App\Models\Community;
use App\Models\Notification;
use App\Models\StorageAlert;
use App\Models\User;

/**
 * The words about the storage of a community (#1909). The numbers are for the people who see the storage: the owner and the
 * admins. Everybody else reads what they can do.
 */
final class StorageMessages
{
    /**
     * The refusal of a file that finds no room. It says nothing about a text: an image can be a cover, or one of a lock screen
     */
    public static function refusal(Community $community, ?User $user, KnowiiStorageKind $kind, int $bytes, int $used, int $limit): StorageFullException
    {
        $isFile = $kind === KnowiiStorageKind::CourseFiles || $kind === KnowiiStorageKind::Replays;
        if ($user === null || ! CommunityRoles::isOwnerOrAdmin($user, $community)) {
            return new StorageFullException('This community has no room for this '.($isFile ? 'file.' : 'image.'));
        }

        $isPersonal = $community->visibility === KnowiiCommunityVisibility::Personal;
        $left = ByteSizes::inWords(max(0, $limit - $used));

        return new StorageFullException(match (true) {
            $isFile => 'This file needs '.ByteSizes::inWords($bytes).', and '.($isPersonal ? 'your personal communities have ' : 'this community has ').$left.' left.',
            $isPersonal => 'Your personal communities have no room for this image: together they use '.self::useOfLimit($used, $limit).'.',
            default => 'This community has no room for this image: it uses '.self::useOfLimit($used, $limit).'.',
        }, ['used_bytes' => $used, 'limit_bytes' => $limit, 'storage_url' => route('communities.storage', ['communitySlug' => $community->slug])]);
    }

    /**
     * The words of a line about a storage that is nearly full or full, or null for a line of another kind
     */
    public static function ofLine(Notification $notification): ?string
    {
        return $notification->storageAlert === null ? null : self::ofAlert($notification->storageAlert, $notification->community);
    }

    /**
     * The one source of these words: the bell, the list, the API and the subject of the email read them here
     */
    public static function ofAlert(StorageAlert $alert, Community $community): string
    {
        $isAccount = $alert->user_id !== null;
        if ($alert->percent === StorageAlert::FULL) {
            // "Almost": a small file can still go through. WARNING: the same words as `full` of storage-words.ts
            return $isAccount ? 'Your personal communities have almost no room for new files' : "{$community->name} has almost no room for new files";
        }
        $use = self::useOfLimit($alert->used_bytes, $alert->limit_bytes);

        return $isAccount ? "Your personal communities use {$use} of their storage" : "{$community->name} uses {$use} of its storage";
    }

    /**
     * "8.1 of 10 GB", "640.0 MB of 1 GB": the unit once when both have the same one
     */
    public static function useOfLimit(int $used, int $limit): string
    {
        [$usedWords, $limitWords] = [ByteSizes::inWords($used), ByteSizes::limitInWords($limit)];
        [$number, $unit] = explode(' ', $usedWords);

        return str_ends_with($limitWords, ' '.$unit) ? $number.' of '.$limitWords : $usedWords.' of '.$limitWords;
    }
}
