<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\Grammar;
use Illuminate\Support\Fluent;

/**
 * Raw statements added to a blueprint as one of its commands, so they run where the blueprint runs that command:
 * after the commands added before them, inside a transaction or not.
 *
 * {@see register()} runs from `CoreServiceProvider::boot()`. It adds a Blueprint macro that adds the command, since
 * `Blueprint::addCommand()` is protected and Laravel binds a macro to the blueprint's own scope. It also adds the
 * grammar macro that compiles a command named `x` with `compileX()` and returns the statements unchanged on every
 * engine. Neither closure is static, because Laravel binds each macro to the object it is called on, and the
 * Blueprint macro names this class in full, because `self` there is the blueprint's scope.
 *
 * The blueprint runs each statement prepared, through `Connection::statement()` with no bindings. PDO reads a literal
 * `?`, or a `:name` such as an SQL PL label, as a placeholder and fails with HY093, so a statement that contains one
 * cannot come through here: run it with `unprepared()` after the blueprint instead.
 */
final class BlueprintStatements
{
    public const string COMMAND = 'laraplateStatements';

    private const string COMPILE_METHOD = 'compileLaraplateStatements';

    /**
     * Registers the Blueprint macro and the grammar macro, once.
     */
    public static function register(): void
    {
        if (! Blueprint::hasMacro('laraplateStatements')) {
            Blueprint::macro('laraplateStatements', function (array $statements): void {
                /** @var Blueprint $this */
                $this->addCommand(BlueprintStatements::COMMAND, ['statements' => $statements]);
            });
        }

        if (! Grammar::hasMacro(self::COMPILE_METHOD)) {
            Grammar::macro(self::COMPILE_METHOD, fn (Blueprint $blueprint, Fluent $command): array => (array) $command->get('statements'));
        }
    }

    /**
     * Adds the statements to the blueprint, after the commands it already holds.
     *
     * @param  non-empty-list<string>  $statements  none may contain a `?` or a `:name` outside a string literal
     */
    public static function add(Blueprint $blueprint, array $statements): void
    {
        $blueprint->laraplateStatements($statements);
    }
}
