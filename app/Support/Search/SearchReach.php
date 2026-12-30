<?php

namespace App\Support\Search;

use App\Enums\KnowiiSearchKind;
use App\Models\Community;
use App\Models\Space;
use App\Models\User;
use App\Support\LessonCommentAccess;
use App\Support\PreviewAccess;
use App\Support\ReadableSpaces;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a person can open in a community now, for its search (#123, ADR 0099). It is made before the search, and the query reads only the
 * entries inside it: a search answers as if everything else did not exist.
 *
 * It holds no rule of its own. It asks the classes that hold the rules of the pages, and it names what is open, never what is closed: a
 * space, a lesson or a kind that it does not know gives no result. SearchReadsWhatThePageShowsTest compares it with the policy of each item.
 */
final readonly class SearchReach
{
    /**
     * @param  Collection<int, Space>  $spaces  The spaces that the person reads, by id
     * @param  list<int>  $previews  The free lessons and pages, which every member reads
     * @param  list<int>  $openLessons  The lessons and pages whose comments the person reads
     */
    private function __construct(private Collection $spaces, private array $previews, private array $openLessons) {}

    /**
     * The caller knows that the reader is a member. Only what these kinds need is read
     *
     * @param  list<KnowiiSearchKind>  $kinds
     */
    public static function of(User $reader, Community $community, array $kinds): self
    {
        $spaces = Space::query()->where('community_id', $community->id)->get();
        $spaces->each(static fn (Space $space): Space => $space->setRelation('community', $community));
        $readable = ReadableSpaces::among($reader, $spaces);
        /** @var list<int> $previews */
        $previews = in_array(KnowiiSearchKind::Page, $kinds, true) ? PreviewAccess::readableBy($reader, $community)->reorder()->toBase()->pluck('pages.id')->all() : [];

        return new self($readable, $previews, in_array(KnowiiSearchKind::Comment, $kinds, true) ? LessonCommentAccess::openIn($reader, $readable) : []);
    }

    /**
     * The condition of an entry `s` that the person can open, with its values. Each kind has its line: a new one without a line has no
     * answer at all
     *
     * @return array{string, list<string>}
     */
    public function condition(KnowiiSearchKind $kind): array
    {
        $spaces = self::list($this->spaces->modelKeys());

        return match ($kind) {
            KnowiiSearchKind::Post => ['s.space_id = any(?::bigint[])', [$spaces]],
            KnowiiSearchKind::Page => ['(s.space_id = any(?::bigint[]) or s.page_id = any(?::bigint[]))', [$spaces, self::list($this->previews)]],
            // On a lesson or a page: the ones whose comments are open. On a post, an event or a resource: the space. A free preview adds nothing
            KnowiiSearchKind::Comment => ['(s.space_id = any(?::bigint[]) and (s.lesson_id is null or s.lesson_id = any(?::bigint[])))', [$spaces, self::list($this->openLessons)]],
        };
    }

    /**
     * A space that the person reads. Null for the space of a free preview that is closed to them
     */
    public function space(int $id): ?Space
    {
        return $this->spaces->get($id);
    }

    /**
     * @param  array<int>  $ids
     */
    private static function list(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
