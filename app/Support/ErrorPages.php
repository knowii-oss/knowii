<?php

namespace App\Support;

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
     * The words of each error.
     *
     * WARNING: aligned with ERROR_TEXTS (error-texts.ts). ErrorPagesTest compares them
     */
    public const array TEXTS = [
        403 => ['title' => 'No access', 'reason' => 'You do not have access to this page.'],
        404 => ['title' => 'Page not found', 'reason' => 'This page does not exist, or it moved.'],
        419 => ['title' => 'Page expired', 'reason' => 'This page was open for too long. Open it again, then try again.'],
        429 => ['title' => 'Too many requests', 'reason' => 'That was too many requests in a short time. Wait a little, then try again.'],
        500 => ['title' => 'Server error', 'reason' => 'Something went wrong on our side. Try again in a minute.'],
        503 => ['title' => 'Under maintenance', 'reason' => 'Knowii is under maintenance. Come back in a few minutes.'],
    ];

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
        // An error page is never indexed: its meta tag says so, as its header (AddRobotsHeader)
        Robots::markAsError($request);

        $answer = self::pageOfTheApplication($request, $status);
        if ($answer === null && $request->hasHeader('X-Inertia')) {
            // The browser has the application already. The shared props can need the database: the page without them is the one
            // of a visitor
            Inertia::flushShared();
            $answer = self::pageOfTheApplication($request, $status);
        }
        $answer ??= response()->view('errors.page', ['status' => $status]);

        $answer->setStatusCode($status);
        if ($exception instanceof HttpExceptionInterface) {
            $answer->headers->add($exception->getHeaders());
        }

        return $answer;
    }

    /**
     * Null when the application cannot give its page
     */
    private static function pageOfTheApplication(Request $request, int $status): ?Response
    {
        try {
            return Inertia::render('Error', [
                'status' => $status,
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
