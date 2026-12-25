<?php

namespace ESolution\DataSources\Services\Runtime;

use ESolution\DataSources\Contracts\RuntimeVariableRegistryInterface;
use ESolution\DataSources\Exceptions\InvalidRuntimeVariableException;

class DynamicVariableParser
{
    public function __construct(
        protected RuntimeVariableRegistryInterface $registry
    ) {
    }

    public function parse(mixed $value, mixed $default = null): mixed
    {
        if (is_array($value)) {
            $resolved = [];

            foreach ($value as $key => $item) {
                $resolved[$key] = $this->parse($item, $default);
            }

            return $resolved;
        }

        if (is_object($value)) {
            $resolved = clone $value;

            foreach (get_object_vars($value) as $key => $item) {
                $resolved->{$key} = $this->parse($item, $default);
            }

            return $resolved;
        }

        if (! is_string($value)) {
            return $value;
        }

        if (! str_contains($value, '{{')) {
            return $value;
        }

        if (preg_match('/^\s*\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}\s*$/', $value, $matches) === 1) {
            return $this->resolveVariable($matches[1], $default);
        }

        return preg_replace_callback('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', function (array $matches) use ($default): string {
            $resolved = $this->resolveVariable($matches[1], $default);

            return $this->stringifyValue($resolved);
        }, $value) ?? $value;
    }

    /**
     * Resolve a runtime variable for use inside SQL: a raw identifier only when
     * the variable is registered with type "identifier" and looks like one;
     * otherwise null and the caller must quote/bind the value.
     *
     * @return array{0: bool, 1: mixed} [isIdentifier, value]
     */
    public function resolveForSql(string $key): array
    {
        $value = $this->resolveVariable($key);
        $definition = $this->registry->get(trim($key));

        if ($definition !== null && $definition->type === 'identifier'
            && is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value) === 1) {
            return [true, $value];
        }

        return [false, $value];
    }

    /**
     * Replace {{ var }} tokens in SQL, passing non-identifier values to $quote.
     */
    public function parseSql(string $sql, \Closure $quote): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', function (array $matches) use ($quote): string {
            [$isIdentifier, $value] = $this->resolveForSql($matches[1]);

            return $isIdentifier ? $value : $quote($value);
        }, $sql) ?? $sql;
    }

    public function parseArray(array $values, mixed $default = null): array
    {
        $resolved = [];

        foreach ($values as $key => $item) {
            $resolved[$key] = $this->parse($item, $default);
        }

        return $resolved;
    }

    /** Check registry membership without evaluating request-dependent resolvers. */
    public function validate(mixed $value): void
    {
        if (is_array($value) || is_object($value)) {
            foreach ($value as $item) {
                $this->validate($item);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }

        preg_match_all('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', $value, $matches);

        foreach ($matches[1] as $key) {
            if (! $this->registry->has($key)) {
                throw new InvalidRuntimeVariableException($key);
            }
        }
    }

    protected function resolveVariable(string $key, mixed $default = null): mixed
    {
        $normalizedKey = trim($key);

        if (! $this->registry->has($normalizedKey)) {
            throw new InvalidRuntimeVariableException($normalizedKey);
        }

        $resolved = $this->registry->resolve($normalizedKey);

        return $resolved === null ? $default : $resolved;
    }

    protected function stringifyValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }
}
