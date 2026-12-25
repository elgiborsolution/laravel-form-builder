<?php

namespace ESolution\DataSources\Support;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Guards writing hook/listener PHP files (and artisan calls) from HTTP requests. */
class HookGeneration
{
    public static function authorize(): void
    {
        if (! config('datasources.allow_hook_generation', false)) {
            throw ValidationException::withMessages([
                'hooks' => 'Hook class generation is disabled. Create the class in your application and reference it instead.',
            ]);
        }

        $ability = config('datasources.permissions.hooks_create');

        if (is_string($ability) && $ability !== '') {
            Gate::authorize($ability);
        }
    }
}
