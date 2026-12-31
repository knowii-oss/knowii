<?php

namespace App\Support;

/**
 * The advisory locks of the database: the first key of each one (`pg_advisory_xact_lock`, `pg_try_advisory_lock`). They are all here,
 * so two locks never get the same number by chance (AdvisoryLocksTest). The number is the issue that brought the lock, then 01, 02.
 */
final class AdvisoryLocks
{
    /**
     * The caps of the invitation mails: of a community, of an account, of the instance (InvitationMailCaps)
     */
    public const int INVITATIONS_OF_COMMUNITY = 1390_01;

    public const int INVITATIONS_OF_ACCOUNT = 1390_02;

    public const int INVITATIONS_OF_INSTANCE = 1713_01;

    /**
     * One import of an audience at a time for a community (ImportAudience)
     */
    public const int AUDIENCE_IMPORT = 1396_01;

    /**
     * The booking of the live rooms of the instance (RoomSlots)
     */
    public const int ROOM_BOOKING = 1932_01;

    /**
     * One capture of an article at a time, from its images to its stored text (ArticleImages)
     */
    public const int ARTICLE_CAPTURE = 1945_01;

    /**
     * One check of an added place for files at a time (CheckPlace)
     */
    public const int PLACE_CHECK = 1943_01;

    /**
     * A writer adds this file now, and its process is alive (NewLines). The second key is the line of the file
     */
    public const int NEW_FILE = 1943_02;

    /**
     * One run of the build of the search at a time (BuildSearch)
     */
    public const int SEARCH_BUILD = 123_01;

    /**
     * One run that stores the films at a time (FinishFilms)
     */
    public const int FINISH_FILMS = 1939_01;
}
