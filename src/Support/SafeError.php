<?php

namespace ESolution\DataSources\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Client-safe exception messages: database/PHP errors are logged under an id and hidden. */
class SafeError
{
    public static function message(\Throwable $exception): string
    {
        if (config('app.debug') || ! self::isInternal($exception)) {
            return $exception->getMessage();
        }

        $id = (string) Str::uuid();
        Log::error('Form builder request failed (error id: ' . $id . ').', ['error_id' => $id, 'exception' => $exception]);

        return 'An unexpected error occurred (error id: ' . $id . ').';
    }

    /** DB driver errors and PHP engine errors may reveal SQL, schema or paths. */
    protected static function isInternal(\Throwable $exception): bool
    {
        return $exception instanceof \PDOException
            || $exception instanceof \Error
            || $exception instanceof \ErrorException;
    }
}
