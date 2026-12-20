<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

const MODULE_NAMESPACE_SKIP_FILE_MARKER = 'rename-module-namespace: skip-file';

/**
 * The marker exempts a file only in its first lines, as the rename script reads it.
 */
const MODULE_NAMESPACE_SKIP_FILE_MARKER_LINES = 20;

const MODULE_NAMESPACE_ROOTS = ['Modules', 'Laraplate'];

const MODULE_NAMESPACE_RESOLVER_FILE = 'Modules/Core/app/Support/ModuleNamespaceResolver.php';

/**
 * Files allowed to spell a module namespace: the resolver itself and the legacy alias table.
 */
const MODULE_NAMESPACE_LITERAL_EXCLUDED_FILES = [
    'Modules/Core/app/Support/ModuleNamespaceResolver.php',
    'Modules/Core/app/Support/LegacyModuleNamespace.php',
];

/**
 * The string literals of a PHP source that build or match a module namespace.
 *
 * An interpolated string is read with each embedded expression rendered as `{expr}`. A bare root compared with
 * `===`, `!==`, `==` or `!=`, on either side, is reported too, and so is one that is a `case` of a `switch`, a
 * condition of a `match` arm or an element of the haystack of `in_array()`: comparing a namespace segment with it is
 * the same hand-built module namespace, split on the separator first.
 *
 * @return list<string>
 */
function module_namespace_literals(string $source): array
{
    $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    $finder = new NodeFinder;
    $printer = new Standard;
    $literals = [];

    foreach ($finder->find($statements, static fn (Node $node): bool => $node instanceof String_ || $node instanceof InterpolatedString) as $node) {
        $value = $node instanceof String_
            ? $node->value
            : implode('', array_map(
                static fn (Expr|InterpolatedStringPart $part): string => $part instanceof InterpolatedStringPart
                    ? $part->value
                    : '{' . $printer->prettyPrintExpr($part) . '}',
                $node->parts,
            ));

        if (module_namespace_literal_is_flagged($value)) {
            $literals[] = $value;
        }
    }

    $comparisons = $finder->find(
        $statements,
        static fn (Node $node): bool => $node instanceof Identical || $node instanceof NotIdentical || $node instanceof Equal || $node instanceof NotEqual,
    );

    foreach ($comparisons as $comparison) {
        assert($comparison instanceof BinaryOp);

        foreach ([$comparison->left, $comparison->right] as $operand) {
            if ($operand instanceof String_ && in_array($operand->value, MODULE_NAMESPACE_ROOTS, true)) {
                $literals[] = $operand->value;
            }
        }
    }

    foreach (module_namespace_compared_values($finder, $statements) as $operand) {
        if ($operand instanceof String_ && in_array($operand->value, MODULE_NAMESPACE_ROOTS, true)) {
            $literals[] = $operand->value;
        }
    }

    return $literals;
}

/**
 * The values a `switch` case, a `match` arm or the haystack of an `in_array()` call compares a subject with.
 *
 * @param  array<Node>  $statements
 * @return list<Node>
 */
function module_namespace_compared_values(NodeFinder $finder, array $statements): array
{
    $values = [];

    foreach ($finder->find($statements, static fn (Node $node): bool => $node instanceof Case_ || $node instanceof MatchArm || $node instanceof FuncCall) as $node) {
        if ($node instanceof Case_ && $node->cond !== null) {
            $values[] = $node->cond;
        }

        if ($node instanceof MatchArm) {
            $values = [...$values, ...($node->conds ?? [])];
        }

        if ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'in_array') {
            $haystack = $node->getArgs()[1]->value ?? null;

            foreach ($haystack instanceof Expr\Array_ ? $haystack->items : [] as $item) {
                $values[] = $item->value;
            }
        }
    }

    return $values;
}

/**
 * Whether the skip-file marker appears in the first lines of a source.
 */
function module_namespace_has_skip_marker(string $source): bool
{
    $header = array_slice(explode("\n", $source, MODULE_NAMESPACE_SKIP_FILE_MARKER_LINES + 1), 0, MODULE_NAMESPACE_SKIP_FILE_MARKER_LINES);

    return str_contains(implode("\n", $header), MODULE_NAMESPACE_SKIP_FILE_MARKER);
}

/**
 * A value with no whitespace that starts with a root, or that holds a root followed by an escaped separator.
 */
function module_namespace_literal_is_flagged(string $value): bool
{
    foreach (['Modules', 'Laraplate'] as $root) {
        if (str_contains($value, $root . '\\\\')) {
            return true;
        }

        if (str_starts_with($value, $root . '\\') && preg_match('/\s/u', $value) !== 1) {
            return true;
        }
    }

    return false;
}

/**
 * References to the `modules.namespace` configuration key in a PHP source.
 */
function module_namespace_config_reads(string $source): int
{
    $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];

    return count((new NodeFinder)->find(
        $statements,
        static fn (Node $node): bool => $node instanceof String_ && $node->value === 'modules.namespace',
    ));
}

/**
 * Every scanned file, of the host and of each module (app, database, routes, config), as a path relative to the
 * project root, minus the excluded ones.
 *
 * The skip-file marker, in the first lines of a file, exempts it only when $honour_skip_marker is true.
 *
 * @param  list<string>  $excluded_files  paths relative to the project root
 * @return array<string, string> relative path => absolute path
 */
function module_namespace_scanned_files(string $project_root, array $excluded_files = MODULE_NAMESPACE_LITERAL_EXCLUDED_FILES, bool $honour_skip_marker = true): array
{
    $files = [];
    $directories = [];

    foreach (['app', 'database', 'routes', 'config'] as $folder) {
        $directories = [
            ...$directories,
            ...(glob($project_root . '/' . $folder, GLOB_ONLYDIR) ?: []),
            ...(glob($project_root . '/Modules/*/' . $folder, GLOB_ONLYDIR) ?: []),
        ];
    }

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $relative_path = str_replace(DIRECTORY_SEPARATOR, '/', mb_substr($path, mb_strlen($project_root) + 1));

            if (in_array($relative_path, $excluded_files, true)) {
                continue;
            }

            if ($honour_skip_marker && module_namespace_has_skip_marker((string) file_get_contents($path))) {
                continue;
            }

            $files[$relative_path] = $path;
        }
    }

    ksort($files);

    return $files;
}

it('flags the literals that build or match a module namespace', function (string $literal, bool $flagged): void {
    $source = '<?php return ' . $literal . ';';

    expect(module_namespace_literals($source))->toHaveCount($flagged ? 1 : 0);
})->with([
    'bare root' => ["'Modules\\\\'", true],
    'module namespace' => ["'Modules\\\\Core'", true],
    'new root with models folder' => ["'Laraplate\\\\CMS\\\\Models\\\\'", true],
    'interpolated module namespace' => ['"Modules\\\\{$module}\\\\Models\\\\Entity"', true],
    'regular expression on the root' => ["'/^Modules\\\\\\\\([^\\\\\\\\]+)\\\\\\\\/'", true],
    'display text with spaces' => ["'Run a bulk import <fg=cyan>(📰 Modules\\\\CMS)</fg=cyan>'", false],
    'generated code' => ["'use Modules\\\\Core\\\\SoftDeletes\\\\SoftDeletes;'", false],
    'class constant' => ['Content::class', false],
    'segment compared with the root' => ["\$segments[0] === 'Modules'", true],
    'root compared with a segment' => ["'Laraplate' != \$segments[0]", true],
    'bare root as a path' => ["base_path('Modules')", false],
    'root as a switch case' => ["(function (string \$segment): int { switch (\$segment) { case 'Modules': return 1; default: return 0; } })('x')", true],
    'root as a match arm' => ["match (\$segments[0]) { 'Laraplate' => 1, default => 0 }", true],
    'root among several conditions of a match arm' => ["match (\$segments[0]) { 'App', 'Modules' => 1, default => 0 }", true],
    'root in an in_array haystack' => ["in_array(\$segments[0], ['Modules', 'App'], true)", true],
    'root as an in_array needle' => ["in_array('Laraplate', \$segments, true)", false],
    'other function with the root in an array' => ["array_merge(\$paths, ['Modules'])", false],
    'match on other strings' => ["match (\$segments[0]) { 'App' => 1, default => 0 }", false],
]);

it('reads the value of a literal, not its source text', function (): void {
    expect(module_namespace_literals('<?php return \'Modules\\\\Core\';'))->toBe(['Modules\\Core'])
        ->and(module_namespace_literals('<?php return "Modules\\\\{$module}\\\\Models\\\\Entity";'))->toBe(['Modules\\{$module}\\Models\\Entity'])
        ->and(module_namespace_literals('<?php return \'/^Modules\\\\\\\\([^\\\\\\\\]+)\\\\\\\\/\';'))->toBe(['/^Modules\\\\([^\\\\]+)\\\\/']);
});

it('ignores names that are not a module root', function (): void {
    expect(module_namespace_literals('<?php return [\'App\\\\Models\\\\User\', \'Acme\\\\Blog\', \'modules\\\\core\', \'Modules\'];'))->toBe([]);
});

it('builds no module namespace by hand in host or module code', function (): void {
    $project_root = dirname(__DIR__, 5);
    $sites = [];

    foreach (module_namespace_scanned_files($project_root) as $relative_path => $path) {
        foreach (module_namespace_literals((string) file_get_contents($path)) as $literal) {
            $sites[] = $relative_path . ': ' . $literal;
        }
    }

    expect($sites)->toBe([]);
});

it('reads the configured module namespace only in the resolver', function (): void {
    $project_root = dirname(__DIR__, 5);
    $sites = [];

    foreach (module_namespace_scanned_files($project_root, [MODULE_NAMESPACE_RESOLVER_FILE], honour_skip_marker: false) as $relative_path => $path) {
        if (module_namespace_config_reads((string) file_get_contents($path)) > 0) {
            $sites[] = $relative_path;
        }
    }

    expect($sites)->toBe([]);
});

it('honours the skip-file marker only in the header of a file', function (): void {
    $root = sys_get_temp_dir() . '/module-namespace-gate-' . bin2hex(random_bytes(6));
    mkdir($root . '/app', 0o777, true);
    file_put_contents($root . '/app/Marked.php', "<?php\n\ndeclare(strict_types=1);\n\n// " . MODULE_NAMESPACE_SKIP_FILE_MARKER . "\n");
    file_put_contents($root . '/app/Mentioned.php', "<?php\n" . str_repeat("//\n", 20) . '// ' . MODULE_NAMESPACE_SKIP_FILE_MARKER . "\n");

    try {
        expect(array_keys(module_namespace_scanned_files($root, [])))->toBe(['app/Mentioned.php'])
            ->and(array_keys(module_namespace_scanned_files($root, [], honour_skip_marker: false)))->toBe(['app/Marked.php', 'app/Mentioned.php']);
    } finally {
        unlink($root . '/app/Marked.php');
        unlink($root . '/app/Mentioned.php');
        rmdir($root . '/app');
        rmdir($root);
    }
});
