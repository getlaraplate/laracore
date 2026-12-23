<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\Grammar;
use Illuminate\Support\Fluent;

/**
 * Raw statements added to a blueprint as one of its commands, so they run where the blueprint runs that command:
 * after the commands added before them, inside a transaction or not.
 *
 * Laravel compiles a command named `x` with the schema grammar's `compileX()`, which a grammar macro provides here,
 * registered on first use; it returns the statements unchanged on every engine. Its closure is not static, because
 * Laravel binds a macro to the grammar it is called on. `Blueprint::addCommand()` is protected, so the command is added
 * by a closure bound to the blueprint's scope.
 */
final class BlueprintStatements
{
    public const string COMMAND = 'laraplateStatements';

    private const string COMPILE_METHOD = 'compileLaraplateStatements';

    /**
     * @param  non-empty-list<string>  $statements
     */
    public static function add(Blueprint $blueprint, array $statements): void
    {
        if (! Grammar::hasMacro(self::COMPILE_METHOD)) {
            Grammar::macro(self::COMPILE_METHOD, fn (Blueprint $blueprint, Fluent $command): array => (array) $command->get('statements'));
        }

        $add = Closure::bind(function (array $statements): void {
            $this->addCommand(BlueprintStatements::COMMAND, ['statements' => $statements]);
        }, $blueprint, Blueprint::class);

        $add($statements);
    }
}
