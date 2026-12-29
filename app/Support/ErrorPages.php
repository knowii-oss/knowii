<?php

namespace App\Support;

use App\Models\Community;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The page of an error, in every environment (#1574): what happened, in words, and one way on. It never says more than the
 * status: a thing that the person may not see and a thing that does not exist give the same page when their status is the same.
 *
 * It is the page `Error` of the application, with the menu of a signed-in person. When the application cannot give it (no
 * database, no file of the front-end build), it is `resources/views/errors/page.blade.php`, which needs only the
 * configuration. The files beside it, one per status, are for an answer that the framework gives alone.
 */
final class ErrorPages
{
    /**
     * The words of each error, with `:name` for the name of the instance. Read them with texts()
     *
     * WARNING: aligned with ERROR_TEXTS (error-texts.ts). ErrorPagesTest compares them
     */
    public const array TEXTS = [
        403 => ['title' => 'No access', 'reason' => 'You do not have access to this page.'],
        404 => ['title' => 'Page not found', 'reason' => 'This page does not exist, or it moved.'],
        419 => ['title' => 'Page expired', 'reason' => 'This page was open for too long. Open it again, then try again.'],
        429 => ['title' => 'Too many requests', 'reason' => 'That was too many requests in a short time. Wait a little, then try again.'],
        500 => ['title' => 'Server error', 'reason' => 'Something went wrong on our side. Try again in a minute.'],
        503 => ['title' => 'Under maintenance', 'reason' => ':name is under maintenance. Come back in a few minutes.'],
    ];

    /**
     * The errors that can go away by themselves: their page has "Try again". The other ones give the same answer again
     */
    private const array CAN_TRY_AGAIN = [419, 429, 500, 503];

    /**
     * The name of the error of a form that came too late.
     *
     * WARNING: aligned with EXPIRED_FORM_ERROR (LostConnection.tsx), which shows its message on every page
     */
    public const string EXPIRED_FORM_ERROR = 'expired_form';

    /**
     * What the open page says after a form that it sent too late: the page stays, with what the person typed
     */
    public const string EXPIRED_FORM_MESSAGE = 'This page was open for too long. Nothing is saved yet: try again.';

    /**
     * The same for the code that ends the set-up of the second factor: the profile page that comes back ends this set-up, so its code to
     * scan opens nothing any more
     */
    public const string EXPIRED_SET_UP_MESSAGE = 'This page was open for too long. Turn on two-factor authentication again, and scan the new code.';

    /**
     * What a person reads after a form that came too late, or after the end of the session
     */
    public static function expiredFormMessage(Request $request): string
    {
        return $request->routeIs('two-factor.confirm') ? self::EXPIRED_SET_UP_MESSAGE : self::EXPIRED_FORM_MESSAGE;
    }

    /**
     * The words of an error on this instance
     *
     * @return array{title: string, reason: string}
     */
    public static function texts(int $status): array
    {
        ['title' => $title, 'reason' => $reason] = self::TEXTS[$status];

        return ['title' => $title, 'reason' => str_replace(':name', self::instanceName(), $reason)];
    }

    /**
     * Where "Try again" goes, with GET. An empty text is the address of the page itself: the browser knows it, and the page
     * does not write it, because it can hold a secret. After a form, it is the page that sent the form: the address of a form
     * can have no page. Null without "Try again"
     */
    public static function tryAgainAddress(Request $request, int $status): ?string
    {
        if (! in_array($status, self::CAN_TRY_AGAIN, true)) {
            return null;
        }
        if ($request->isMethodSafe()) {
            return '';
        }
        $sender = $request->headers->get('Referer') ?? '';

        // Only a page of this instance
        return str_starts_with($sender, $request->getSchemeAndHttpHost().'/') ? $sender : null;
    }

    /**
     * Whether the page of the error takes the place of an answer with this status. A developer keeps the report of the
     * framework for a failure of the code
     */
    public static function covers(int $status): bool
    {
        return array_key_exists($status, self::TEXTS) && ! ($status === 500 && app()->isLocal() && config('app.debug') === true);
    }

    /**
     * The page of the error, with the status and the headers of the error (Retry-After, X-RateLimit-*)
     */
    public static function answer(Request $request, int $status, Throwable $exception): Response
    {
        // The same as for every page: a page asks for the encryption of the history only where the browser can do it
        BrowserHistory::decideEncryption($request);
        // An error page is never indexed: its meta tag says so each time. The header (AddRobotsHeader) says it too, when the request
        // reached the web middleware
        Robots::markAsError($request);

        $answer = self::pageOfTheApplication($request, $status, static fn (): ?array => self::communityOfTheReader($request, $status));
        if ($answer === null && $request->hasHeader('X-Inertia')) {
            // The browser has the application already. The shared props can need the database: the page without them is the one
            // of a visitor
            Inertia::flushShared();
            $answer = self::pageOfTheApplication($request, $status, static fn (): ?array => null);
        }
        $answer ??= response()->view('errors.page', ['status' => $status]);

        $answer->setStatusCode($status);
        if ($exception instanceof HttpExceptionInterface) {
            $answer->headers->add($exception->getHeaders());
        }

        return $answer;
    }

    /**
     * The community of the address, for a member of it: their way back from a 403 or a 404. It follows from the address and the
     * account alone, never from what the address names inside the community. For everyone else it is null, as for a community
     * that does not exist
     *
     * @return array{name: string, slug: string}|null
     */
    private static function communityOfTheReader(Request $request, int $status): ?array
    {
        $user = $request->user();
        $slug = $request->segment(2);
        if (! in_array($status, [403, 404], true) || $request->segment(1) !== 'community' || $slug === null || ! $user instanceof User) {
            return null;
        }
        $community = Community::query()->where('slug', $slug)->first();

        return $community !== null && PublicCommunity::isMember($user, $community) ? ['name' => $community->name, 'slug' => $community->slug] : null;
    }

    private static function instanceName(): string
    {
        $name = config('app.name');

        // The page of an error never fails for a value of the configuration
        return is_string($name) ? $name : '';
    }

    /**
     * Null when the application cannot give its page
     *
     * @param  Closure(): (array{name: string, slug: string}|null)  $community
     */
    private static function pageOfTheApplication(Request $request, int $status, Closure $community): ?Response
    {
        try {
            return Inertia::render('Error', [
                'status' => $status,
                'instanceName' => self::instanceName(),
                'tryAgain' => self::tryAgainAddress($request, $status),
                // Whether the form itself was refused. A form that the server took leads to a page, with GET, and that page can fail too:
                // the application then never says that the form did not work (LostConnection.tsx)
                'isOfForm' => ! $request->isMethodSafe(),
                'communityOfReader' => $community(),
                // The two values of the footer, also when the failure came before the shared props (maintenance mode, a
                // middleware that failed): they read only the configuration and the folder of the legal texts
                'instance' => static fn (): array => InstanceValues::pageProp(),
                'legalPages' => static fn (): array => LegalPages::available(),
            ])->toResponse($request);
        } catch (Throwable $failure) {
            report($failure);

            return null;
        }
    }
}
