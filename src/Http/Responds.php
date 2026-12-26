<?php

namespace ESolution\DataSources\Http;

use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every JSON body the package builds goes through here.
 *
 * Envelope off (default): exactly the legacy `response()->json($body, $status)` (same JsonResponse).
 * Envelope on (config elgibor.responses.envelope): the legacy body converted by the mechanical rule of the
 * Phase B design: a package `{status, message, data}` body keeps its message and data (other keys join
 * data, `meta` stays meta); any other body becomes `data`; an error keeps its status and becomes
 * `{message, errors}` (`message` = old message ?? old error ?? reason phrase; 5xx text hidden unless app.debug).
 */
final class Responds
{
    /** @param  array<string, string|string[]>  $headers */
    public static function json(mixed $body, int $status = 200, array $headers = []): JsonResponse
    {
        if (! self::enveloped()) {
            return new JsonResponse($body, $status, $headers);
        }

        [$message, $data, $errors, $meta] = $status >= 400 ? self::error($body, $status) : self::success($body, $status);

        // ApiResponse's shape and key order, built here as a literal so dedoc/scramble documents it.
        $envelope = ['status' => $status, 'message' => $message, 'data' => $data, 'errors' => $errors];

        return new JsonResponse($meta === null ? $envelope : $envelope + ['meta' => $meta], $status, $headers);
    }

    /** Legacy "not found" answered with HTTP 400; a 404 when the envelope is on. */
    public static function notFound(mixed $body): JsonResponse
    {
        return self::enveloped() ? self::json($body, 404) : new JsonResponse($body, 400);
    }

    /**
     * Envelope only when the app enabled it and the request is on one of this package's routes, so a
     * package service called from a host or another package's route keeps answering the legacy body.
     */
    private static function enveloped(): bool
    {
        $app = app();

        return $app->bound('config') && ApiResponse::enabled()
            && $app->bound('request') && PackageRoutes::packageOf($app->make('request')) === 'datasources';
    }

    /** @return array{0: string, 1: mixed, 2: null, 3: mixed} */
    private static function success(mixed $body, int $status): array
    {
        $reason = Response::$statusTexts[$status] ?? 'OK';

        // Only the package's own {status, message, ...} bodies are unwrapped; models, lists and other arrays are the data.
        $legacyEnvelope = is_array($body) && ! array_is_list($body)
            && (array_key_exists('message', $body) || is_int($body['status'] ?? null) && array_key_exists('data', $body));
        if (! $legacyEnvelope) {
            return self::page($reason, $body) ?? [$reason, $body, null, null];
        }

        $message = is_string($body['message'] ?? null) && $body['message'] !== '' ? $body['message'] : $reason;
        $rest = array_diff_key($body, array_flip(['status', 'message', 'success']));
        $meta = $rest['meta'] ?? null;
        unset($rest['meta']);
        $data = array_keys($rest) === ['data'] ? $rest['data'] : ($rest === [] ? null : $rest);

        return self::page($message, $data) ?? [$message, $data, null, $meta];
    }

    /**
     * A paginator or its toArray() (the body, or the data of a {status, message, data} body) becomes items + meta.
     *
     * @return array{0: string, 1: mixed, 2: null, 3: mixed}|null
     */
    private static function page(string $message, mixed $data): ?array
    {
        // Runtime data sources hand over LengthAwarePaginator::toArray().
        if (is_array($data) && array_key_exists('data', $data) && isset($data['current_page'], $data['per_page'], $data['total'], $data['last_page'])) {
            return [$message, $data['data'], null, [
                'current_page' => $data['current_page'], 'per_page' => $data['per_page'], 'total' => $data['total'], 'last_page' => $data['last_page'],
            ]];
        }
        if (! $data instanceof Paginator && ! $data instanceof CursorPaginator) {
            return null;
        }
        $page = ApiResponse::paginated($data)->getData(true);

        return [$message, $page['data'], null, $page['meta']];
    }

    /** @return array{0: string, 1: null, 2: mixed, 3: null} */
    private static function error(mixed $body, int $status): array
    {
        $body = is_array($body) ? $body : [];
        $message = match (true) {
            $status >= 500 && ! config('app.debug') => 'Server error.',
            is_string($body['message'] ?? null) && $body['message'] !== '' => $body['message'],
            is_string($body['error'] ?? null) && $body['error'] !== '' => $body['error'],
            default => Response::$statusTexts[$status] ?? 'Error',
        };
        $errors = $body['errors'] ?? match (true) {
            is_array($body['error'] ?? null) => $body['error'],      // {error: {field: [...]}, message}
            is_array($body['data']['errors'] ?? null) => $body['data']['errors'], // import builder {success, message, data: {errors}}
            default => null,
        };

        return [$message, null, $errors, null];
    }
}
