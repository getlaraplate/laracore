<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

const MODULE_NAMESPACE_SKIP_FILE_MARKER = 'rename-module-namespace: skip-file';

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
 * An interpolated string is read with each embedded expression rendered as `{expr}`.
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

    return $literals;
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
 * Every scanned module file as a path relative to the project root, minus the excluded ones.
 *
 * The skip-file marker exempts a file from the literal scan only when $honour_skip_marker is true.
 *
 * @return array<string, string> relative path => absolute path
 */
function module_namespace_scanned_files(string $project_root, bool $honour_skip_marker = true): array
{
    $files = [];
    $directories = [];

    foreach (['app', 'database', 'routes', 'config'] as $folder) {
        $directories = [...$directories, ...(glob($project_root . '/Modules/*/' . $folder, GLOB_ONLYDIR) ?: [])];
    }

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $relative_path = str_replace(DIRECTORY_SEPARATOR, '/', mb_substr($path, mb_strlen($project_root) + 1));

            if (in_array($relative_path, MODULE_NAMESPACE_LITERAL_EXCLUDED_FILES, true)) {
                continue;
            }

            if ($honour_skip_marker && str_contains((string) file_get_contents($path), MODULE_NAMESPACE_SKIP_FILE_MARKER)) {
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
]);

it('reads the value of a literal, not its source text', function (): void {
    expect(module_namespace_literals('<?php return \'Modules\\\\Core\';'))->toBe(['Modules\\Core'])
        ->and(module_namespace_literals('<?php return "Modules\\\\{$module}\\\\Models\\\\Entity";'))->toBe(['Modules\\{$module}\\Models\\Entity'])
        ->and(module_namespace_literals('<?php return \'/^Modules\\\\\\\\([^\\\\\\\\]+)\\\\\\\\/\';'))->toBe(['/^Modules\\\\([^\\\\]+)\\\\/']);
});

it('ignores names that are not a module root', function (): void {
    expect(module_namespace_literals('<?php return [\'App\\\\Models\\\\User\', \'Acme\\\\Blog\', \'modules\\\\core\', \'Modules\'];'))->toBe([]);
});

it('builds no module namespace by hand in module code', function (): void {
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

    foreach (module_namespace_scanned_files($project_root, honour_skip_marker: false) as $relative_path => $path) {
        if (module_namespace_config_reads((string) file_get_contents($path)) > 0) {
            $sites[] = $relative_path;
        }
    }

    expect($sites)->toBe([]);
});
