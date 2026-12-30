<?php

namespace App\Enums;

/**
 * The kinds of files of the members (#1943, ADR 0100). A community has one place for each of the first three, in its row. The
 * pictures belong to the instance, because communities share them.
 *
 * A new kind needs its place in `places` of config/filesystems.php, its form of a path here, its delete, and its line in
 * PlacesOfACommunityTest.
 */
enum KnowiiFileKind: string
{
    /** The files that managers add to a course, a section or a lesson */
    case CourseFiles = 'course_files';

    /** The stored films of the replays */
    case Films = 'films';

    /** The images of texts, covers, lock screens and captured articles, with their smaller versions */
    case Images = 'images';

    /** The pictures of accounts, and the covers and icons of web pages */
    case Pictures = 'pictures';

    /**
     * The column of `communities` that names the place of new files of this kind. Null: the place is the one of the instance
     */
    public function column(): ?string
    {
        return match ($this) {
            self::CourseFiles => 'course_files_place',
            self::Films => 'films_place',
            self::Images => 'images_place',
            self::Pictures => null,
        };
    }

    /**
     * Whether the application asks a right before it gives a file of this kind. A place holds private files, or the others, and never
     * both
     */
    public function isPrivate(): bool
    {
        return match ($this) {
            self::CourseFiles, self::Films => true,
            self::Images, self::Pictures => false,
        };
    }

    /**
     * Whether a new file of this kind can have this path. The files of a community are in the folder of this community. An image of an
     * article is in the folder of its article
     *
     * @param  ?string  $community  The cuid of the community. Null for a picture
     */
    public function takes(string $path, ?string $community): bool
    {
        $owner = preg_quote((string) $community, '~');
        $name = '[a-z0-9]+';
        $form = match ($this) {
            self::CourseFiles => "course-materials/{$owner}/{$name}/[a-z0-9-]+",
            self::Films => "films/{$owner}/{$name}",
            self::Images => "(uploads/{$owner}/\d{4}/\d{2}/{$name}(-\d+)?|community-resources/{$name}/images/{$name})",
            self::Pictures => "(avatars/{$name}/{$name}|resources/{$name}/(cover|favicon)-{$name})",
        };

        return ($this === self::Pictures || $owner !== '') && preg_match("~\A{$form}\.{$name}\z~i", $path) === 1;
    }
}
