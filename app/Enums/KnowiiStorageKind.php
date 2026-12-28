<?php

namespace App\Enums;

/**
 * The kinds of files that count for the storage of a community (#1909, ADR 0089)
 *
 * WARNING: aligned with STORAGE_KINDS (community-storage.schema.ts)
 */
enum KnowiiStorageKind: string
{
    /** The stored films of the replays (#1937) */
    case Replays = 'replays';

    /** The images of posts, comments, chats, pages, events and lock screens, with their smaller versions */
    case Images = 'images';

    case CourseFiles = 'course_files';

    /** The images of the captured articles */
    case ArticleImages = 'article_images';
}
