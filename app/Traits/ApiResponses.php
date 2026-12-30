<?php

namespace App\Traits;

use App\Enums\KnowiiApiResponseCategory;
use App\Enums\KnowiiApiResponseType;
use App\Http\Controllers\API\KnowiiApiResponse;
use App\Support\StandardRefusals;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

/**
 * Trait for handling API responses and ensuring API design consistency.
 */
trait ApiResponses
{
    /**
     * Newly created entity
     *
     * @param  array<string, bool|int|string|array<string, int|null>|list<array<string, array<string, string>|string>>|null>|null  $metadata
     */
    final public static function created(JsonResource $data, string $message = 'Success', ?array $metadata = null): JsonResponse
    {
        return self::success($message, $metadata, $data, Response::HTTP_CREATED);
    }

    /**
     * Deleted entity
     */
    final public static function deleted(): Response
    {
        return response()->noContent();
    }

    /**
     * Success
     *
     * @param  array<string, bool|int|string|array<string, int|null>|list<array<string, array<string, string>|string>>|list<string>|null>|null  $metadata
     * @param  non-empty-array<mixed>|JsonResource|null  $data  the JSON payload of the endpoint. A list goes through successList(): it can be empty
     */
    final public static function success(string $message = 'Success', ?array $metadata = null, array|JsonResource|null $data = null, int $statusCode = Response::HTTP_OK): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::Success, $message, $metadata, $data, null);

        return response()->json($knowiiResponse->jsonSerialize(), $statusCode);
    }

    /**
     * Success with a list of plain items: an empty list is the JSON list `[]`. `success()` sends an empty array as the
     * JSON object `{}`, which a client that expects a list cannot read.
     *
     * @param  array<int, array<string, array<int|string, BackedEnum|JsonResource|array<string, array<string, string>|bool|string|null>|bool|string|null>|JsonResource|bool|int|string|null>|string>  $items  the keys are dropped
     * @param  array<string, array<string, int|null>>|null  $metadata  the pagination
     */
    final public static function successList(string $message, array $items, ?array $metadata = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::Success, $message, $metadata, array_values($items), null)->asList();

        return response()->json($knowiiResponse->jsonSerialize());
    }

    /**
     * Return an authentication issue response. Words that the application wrote for the person are `business` (ADR 0011): a screen
     * shows them. The standard text of the framework stays `security`.
     *
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     * @param  array<string, array<int, string>>|null  $errorDetails
     */
    final public static function authenticationIssue(string $message, ?array $metadata = null, ?array $errorDetails = []): JsonResponse
    {
        $category = StandardRefusals::holds($message) ? KnowiiApiResponseCategory::Security : KnowiiApiResponseCategory::Business;
        $knowiiResponse = new KnowiiApiResponse($category, KnowiiApiResponseType::AuthenticationIssue, $message, $metadata, null, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_UNAUTHORIZED);
    }

    /**
     * Return an authorization issue response, with the same rule for the category as `authenticationIssue()`.
     *
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     * @param  array<string, array<int, string>>|null  $errorDetails
     */
    final public static function authorizationIssue(string $message, ?array $metadata = null, ?array $errorDetails = []): JsonResponse
    {
        $category = StandardRefusals::holds($message) ? KnowiiApiResponseCategory::Security : KnowiiApiResponseCategory::Business;
        $knowiiResponse = new KnowiiApiResponse($category, KnowiiApiResponseType::AuthorizationIssue, $message, $metadata, null, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_FORBIDDEN);
    }

    /**
     * Return a not found issue response.
     *
     * @param  ?string  $message  Words that the application writes for the person; null: the standard text
     */
    final public static function notFoundIssue(?string $message = null): JsonResponse
    {
        $category = $message === null ? KnowiiApiResponseCategory::Technical : KnowiiApiResponseCategory::Business;
        $knowiiResponse = new KnowiiApiResponse($category, KnowiiApiResponseType::NotFound, $message ?? 'Not found', null, null, null);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_NOT_FOUND);
    }

    /**
     * Return a validation issue response.
     * Reference: https://github.com/NationalBankBelgium/REST-API-Design-Guide/wiki/HTTP-Status-Codes-Client-Error-%284xx%29
     *
     * @param  array<string, array<int, string>>  $errorDetails
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     */
    final public static function validationIssue(string $message, array $errorDetails, ?array $metadata = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::ValidationIssue, $message, $metadata, null, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_BAD_REQUEST);
    }

    /**
     * Return an unsupported media type response (the request body was not JSON). Its text is for the person who writes a program.
     *
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     */
    final public static function unsupportedMediaTypeIssue(string $message = 'Only JSON input is accepted. Set the Content-Type header to application/json.', ?array $metadata = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Technical, KnowiiApiResponseType::UnsupportedMediaType, $message, $metadata, null, null);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
    }

    /**
     * Return a business issue response.
     * Reference: https://github.com/NationalBankBelgium/REST-API-Design-Guide/wiki/HTTP-Status-Codes-Client-Error-%284xx%29
     *
     * @param  array<string, array<int, string>>  $errorDetails
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     */
    final public static function businessIssue(string $message, array $errorDetails, ?array $metadata = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::BusinessIssue, $message, $metadata, null, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Return a business issue response for a state that another person changed first (409 Conflict): the message tells
     * the reader what changed. `data` can hold the state of now, in the shape of a success.
     *
     * @param  array<string, array<int, string>>  $errorDetails
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     */
    final public static function conflictIssue(string $message, array $errorDetails = [], ?array $metadata = null, ?JsonResource $data = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::BusinessIssue, $message, $metadata, $data, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_CONFLICT);
    }

    /**
     * Return a response for an HTTP error that has no dedicated helper (e.g., 405, 429).
     * Keeps the status code and the headers of the HTTP exception (e.g., Allow, Retry-After).
     *
     * @param  array<string, string>  $headers
     * @param  ?string  $message  Words that the application writes for the person (a limit of a form); null: the standard text
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata  The reason, for a program
     */
    final public static function httpIssue(int $statusCode, array $headers = [], ?string $message = null, ?array $metadata = null): JsonResponse
    {
        [$category, $type] = match ($statusCode) {
            Response::HTTP_METHOD_NOT_ALLOWED => [KnowiiApiResponseCategory::Technical, KnowiiApiResponseType::MethodNotAllowed],
            Response::HTTP_TOO_MANY_REQUESTS => [KnowiiApiResponseCategory::Security, KnowiiApiResponseType::TooManyRequests],
            default => [KnowiiApiResponseCategory::Technical, KnowiiApiResponseType::HttpIssue],
        };

        // Words for the person: a screen shows them (ADR 0011)
        $category = $message === null ? $category : KnowiiApiResponseCategory::Business;

        // WARNING: never use the message of an exception of the framework: it can expose internal details
        $message ??= Response::$statusTexts[$statusCode] ?? 'HTTP error';

        $knowiiResponse = new KnowiiApiResponse($category, $type, $message, $metadata, null, null);

        return response()->json($knowiiResponse->jsonSerialize(), $statusCode, $headers);
    }

    /**
     * Return a technical issue response.
     * Reference: https://github.com/NationalBankBelgium/REST-API-Design-Guide/wiki/HTTP-Status-Codes-Server-Error-%285xx%29
     *
     * @param  array<string, array<int, string>>  $errorDetails
     * @param  array<string, bool|int|string|array<string, int|string|null>|list<string>|null>|null  $metadata
     */
    final public static function technicalIssue(string $message = 'Internal Server Error', array $errorDetails = [], ?array $metadata = null): JsonResponse
    {
        $knowiiResponse = new KnowiiApiResponse(KnowiiApiResponseCategory::Technical, KnowiiApiResponseType::InternalError, $message, $metadata, null, $errorDetails);

        return response()->json($knowiiResponse->jsonSerialize(), Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}
