<?php

namespace App\Actions\Files;

use App\Contracts\Files\ListsPlaces;
use App\Enums\KnowiiFileKind;
use App\Models\Community;
use App\Support\Files\FilePlaces;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlacesInUse;
use App\Support\Files\PlacesOfNewCommunities;
use App\Support\Files\PlaceState;
use App\Support\Files\StorageCheck;

/**
 * What is at each place, and what still names it (#1943, ADR 0100)
 */
final class ListPlaces implements ListsPlaces
{
    final public function list(): array
    {
        $uses = PlacesInUse::all();
        /** @var array<string, list<string>> $settings */
        $settings = config('filesystems.places', FilePlaces::OF_TODAY);
        $names = array_unique([...array_keys($settings), ...array_keys($uses)]);

        return array_values(array_map(static function (string $name) use ($uses): array {
            $isAdded = FilePlaces::isAdded($name);
            $state = PlaceState::of($name);
            $folder = PlaceFolder::of($name);
            $use = $uses[$name] ?? ['files' => 0, 'bytes' => 0, 'communities' => 0];
            $named = PlacesOfNewCommunities::settingsThatName($name);

            return [
                'name' => $name,
                'isAdded' => $isAdded,
                'isOpen' => $state->writes,
                'problem' => $state->problem ?? ($isAdded ? StorageCheck::warning($name) : null),
                ...$use,
                'settings' => $named,
                'freeBytes' => $folder?->freeBytes(),
                'totalBytes' => $folder?->totalBytes(),
                'canGo' => $isAdded && $use['files'] === 0 && $use['communities'] === 0 && $named === [],
            ];
        }, $names));
    }

    final public function communitiesElsewhere(): array
    {
        $new = PlacesOfNewCommunities::columns();
        $count = static function (KnowiiFileKind $kind, string $today) use ($new): int {
            $column = (string) $kind->column();

            return Community::query()->where($column, '!=', $new[$column] ?? $today)->count();
        };

        return ['course_files' => $count(KnowiiFileKind::CourseFiles, 'local'), 'films' => $count(KnowiiFileKind::Films, FilePlaces::holding(KnowiiFileKind::Films)[0])];
    }
}
