<?php

declare(strict_types=1);

namespace Modules\Core\Support;

use Modules\Core\Contracts\IModuleNamespaceResolver;

/**
 * Maps the class names Laraplate's modules had under their old root to the names they have under the new one.
 *
 * Old names survive the rename in queued jobs, cached values and stored columns. A module name maps only when the
 * installed module of that name is Laraplate's, read from its declared root: an application module named like a
 * Laraplate one, still under the old root, keeps its names.
 *
 * A value that carries PHP-serialized data is never rewritten, in either direction: a longer name would break the
 * length prefix of its `O:`, `C:` or `s:` token and make the whole value unreadable. Such a value is recognised by a
 * token `a:`, `O:`, `C:` or `s:` followed by a length and a colon, at the start of the value or right after `{`, `;`
 * or a double quote, which also catches a serialized command inside a JSON queue payload. Serialized, queued and
 * cached values keep their old names and load through the alias LegacyClassAutoloader makes.
 *
 * Only the single and the doubled backslash forms are rewritten. The quadruple form, JSON nested in JSON, is left
 * as it is.
 *
 * Both roots are built from parts, so the scripted rename finds no namespace literal to rewrite here.
 */
final readonly class LegacyModuleNamespace
{
    /**
     * The names of the eight Laraplate modules.
     *
     * @var list<string>
     */
    public const array NAMES = ['Core', 'CMS', 'AI', 'ERP', 'MES', 'SAO', 'Shop', 'CRM'];

    /**
     * The root the Laraplate modules had before the rename.
     */
    public const string OLD_ROOT = 'Modules';

    /**
     * The root the Laraplate modules have after the rename.
     */
    public const string NEW_ROOT = 'Laraplate';

    /**
     * A PHP serialization token at the start of a value or right after `{`, `;` or a double quote.
     */
    private const string SERIALIZED_TOKEN = '/(?:^|[{;"])[aOCs]:\\d+:/';

    public function __construct(private IModuleNamespaceResolver $resolver) {}

    /**
     * Whether the installed module of this name is Laraplate's, that is, no longer under the old root.
     */
    public function appliesTo(string $module): bool
    {
        return in_array($module, self::NAMES, true)
            && ! str_starts_with($this->resolver->rootOf($module) . '\\', self::OLD_ROOT . '\\');
    }

    /**
     * Rewrites every old class name in a value to its new name, in the single and the doubled backslash form.
     *
     * A value carrying PHP-serialized data is returned unchanged.
     */
    public function forward(string $value): string
    {
        return $this->swap($value, self::OLD_ROOT, self::NEW_ROOT);
    }

    /**
     * Rewrites every new class name in a value back to its old name: the inverse of forward().
     *
     * A value carrying PHP-serialized data is returned unchanged.
     */
    public function backward(string $value): string
    {
        return $this->swap($value, self::NEW_ROOT, self::OLD_ROOT);
    }

    /**
     * Replaces `<from>\<Name>\` with `<to>\<Name>\` for every name this applies to.
     *
     * The separator after the name must repeat the one after the root, which is the boundary that keeps a longer
     * module name out. The root must not continue a longer name, such as an application namespace ending in it.
     */
    private function swap(string $value, string $from, string $to): string
    {
        if (! str_contains($value, $from) || preg_match(self::SERIALIZED_TOKEN, $value) === 1) {
            return $value;
        }

        $names = array_values(array_filter(self::NAMES, $this->appliesTo(...)));

        if ($names === []) {
            return $value;
        }

        $alternatives = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
        $pattern = '/(?<!\w)(?<!\w\\\\)(?<!\w\\\\\\\\)' . preg_quote($from, '/') . '(\\\\{1,2})(' . $alternatives . ')\1/';

        return (string) preg_replace($pattern, $to . '${1}${2}${1}', $value);
    }
}
