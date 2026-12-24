<?php

declare(strict_types=1);

/**
 * Namespace-local function overrides for testing the MakeModelTranslatableCommand.
 *
 * These overrides live in the same namespace as the command so that unqualified
 * calls in production code resolve here during tests, without changing the
 * application logic.
 */

namespace Laraplate\Core\Console;

use Laraplate\Core\Tests\Fixtures\HandleTestContext;

function models(bool $onlyActive = true): array
{
    if (HandleTestContext::$models_from_global_helpers) {
        return \models($onlyActive);
    }

    return HandleTestContext::$models;
}

function class_uses_trait(string|object $class, string $uses, bool $recursive = true): bool
{
    if (HandleTestContext::$models_from_global_helpers) {
        return \class_uses_trait($class, $uses, $recursive);
    }

    return HandleTestContext::$uses_trait;
}

function app_path(string $path = ''): string
{
    // Stay inert unless a test configures a sandbox base — otherwise every
    // Laraplate\Core\Console command would resolve broken paths like `/Filament/...`
    // for the rest of the process after this fixture is loaded at file scope.
    if (HandleTestContext::$app_base === '') {
        return \app_path($path);
    }

    return HandleTestContext::$app_base . '/' . mb_ltrim($path, '/');
}

function database_path(string $path = ''): string
{
    if (HandleTestContext::$db_base === '') {
        return \database_path($path);
    }

    return HandleTestContext::$db_base . '/' . mb_ltrim($path, '/');
}

/**
 * By default this delegates to the real config() helper: the fixture is required
 * at file scope and shadows config() for the whole Laraplate\Core\Console namespace
 * for the rest of the process, so any unrelated command reached afterwards (e.g.
 * perf:crud) must keep reading the real config. Only when a handle test flips
 * {@see HandleTestContext::$config_from_global_helpers} off does it read from the
 * stub map, returning the default for unstubbed keys so the command under test
 * stays sandboxed instead of resolving real module paths and writing into the
 * repo. The array setter form always delegates to the real helper.
 *
 * @param  array<string, mixed>|string|null  $key
 */
function config(array|string|null $key = null, mixed $default = null): mixed
{
    if (is_array($key) || HandleTestContext::$config_from_global_helpers) {
        return \config($key, $default);
    }

    return HandleTestContext::$config[$key] ?? $default;
}

function module_path(string $module, string $path = ''): string
{
    HandleTestContext::$module_path_modules[] = $module;

    $base = HandleTestContext::$module_base !== ''
        ? HandleTestContext::$module_base
        // Fallback for tests when a base is not explicitly provided
        : dirname(__DIR__, 3) . '/' . $module;

    return mb_rtrim($base, '/') . '/' . mb_ltrim($path, '/');
}
