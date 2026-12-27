<?php

namespace App\Enums;

/**
 * Where a file is shown (#1909): the list of the largest files names the place, so that a person can delete the file there
 *
 * WARNING: aligned with STORAGE_PLACES (community-storage.schema.ts)
 */
enum KnowiiStoragePlace: string
{
    case Post = 'post';
    case Comment = 'comment';
    /** A page, a lesson or a section of a course */
    case Page = 'page';
    case ChatMessage = 'chat_message';
    case Event = 'event';
    case LockScreen = 'lock_screen';
    /** A file of the whole course */
    case Course = 'course';
    case Article = 'article';
}
