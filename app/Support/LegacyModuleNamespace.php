<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use Laraplate\Core\Contracts\IModuleNamespaceResolver;

/**
 * Maps the class names Laraplate's modules had under their old root to the names they have under the new one.
 *
 * Old names survive the rename in queued jobs, cached values and stored columns. A module name maps only when the
 * installed module of that name is Laraplate's, read from its declared root: an application module named like a
 * Laraplate one, still under the old root, keeps its names.
 *
 * A value that carries PHP-serialized data is never rewritten, in either direction: a longer name would break the
 * length prefix of its `O:`, `C:`, `E:`, `s:` or `S:` token and make the whole value unreadable. Such a value is
 * recognised by a token `a:`, `O:`, `C:`, `E:`, `s:` or `S:` followed by a length and a colon, at the start of the
 * value or right after `{`, `;` or a double quote, which also catches a serialized command inside a JSON queue
 * payload. Cached values keep their old names and load through the alias LegacyClassAutoloader makes; a queued
 * command is rewritten token by token by LegacySerializedPayload before it is unserialized.
 *
 * Three spellings of the separator are rewritten: the single backslash of a plain value, the doubled one of a JSON
 * string, and the quadruple one of a JSON string nested in a JSON string, such as a versioned attribute holding JSON.
 * The same separator must follow the root and the name. In the doubled form a name may follow a JSON escape
 * sequence (`\n`, `\t`, `\r`, `\b`, `\f`) directly; the escape of a nested JSON string is not recognised.
 *
 * Both roots are built from parts, so the scripted rename finds no namespace literal to rewrite here.
 */
final class LegacyModuleNamespace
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
    private const string SERIALIZED_TOKEN = '/(?:^|[{;"])[aOCsES]:\\d+:/';

    /**
     * The compiled pattern of swap() per direction and set of names this applies to: the set follows the installed
     * modules, so it is part of the key.
     *
     * @var array<string, string>
     */
    private array $patterns = [];

    public function __construct(private readonly IModuleNamespaceResolver $resolver) {}

    /**
     * Whether the installed module of this name is Laraplate's, that is, no longer under the old root.
     */
    public function appliesTo(string $module): bool
    {
        return in_array($module, self::NAMES, true)
            && ! str_starts_with($this->resolver->rootOf($module) . '\\', self::OLD_ROOT . '\\');
    }

    /**
     * Whether any Laraplate module has left the old root, the only case with names to rewrite either way.
     */
    public function appliesToAny(): bool
    {
        foreach (self::NAMES as $name) {
            if ($this->appliesTo($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rewrites every old class name in a value to its new name, in the single, doubled and quadruple backslash forms.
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
     * Whether a value carries PHP-serialized data, which forward() and backward() leave unchanged.
     */
    public function carriesSerializedData(string $value): bool
    {
        return preg_match(self::SERIALIZED_TOKEN, $value) === 1;
    }

    /**
     * Replaces `<from>\<Name>\` with `<to>\<Name>\` for every name this applies to.
     */
    private function swap(string $value, string $from, string $to): string
    {
        if (! str_contains($value, $from) || $this->carriesSerializedData($value)) {
            return $value;
        }

        $names = array_values(array_filter(self::NAMES, $this->appliesTo(...)));

        if ($names === []) {
            return $value;
        }

        return (string) preg_replace($this->pattern($from, $names), $to . '${1}${2}${1}', $value);
    }

    /**
     * The pattern of swap() for a root and the names this applies to, compiled once per pair.
     *
     * The separator after the root is one, two or four backslashes, the four tried first, and the separator after the
     * name must repeat it, which is the boundary that keeps a longer module name and mixed separators out. The root
     * must not continue a longer name, such as an application namespace ending in it: no word character right before
     * it, alone or followed by one to four backslashes. The second branch takes a root right after a JSON escape
     * sequence, a single backslash and one of `bfnrt`, and only with the doubled separator of a JSON string: in a
     * plain value `\nModules` is a segment of a longer name.
     *
     * @param  non-empty-list<string>  $names
     */
    private function pattern(string $from, array $names): string
    {
        $key = $from . ':' . implode(',', $names);

        if (isset($this->patterns[$key])) {
            return $this->patterns[$key];
        }

        $root = preg_quote($from, '/');
        $alternatives = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
        $not_after_a_name = '(?<!\w)(?<!\w\\\\)(?<!\w\\\\{2})(?<!\w\\\\{3})(?<!\w\\\\{4})';
        $plain = $not_after_a_name . $root . '(\\\\{4}|\\\\{1,2})(' . $alternatives . ')\1';
        $escaped = '(?<=(?<!\\\\)\\\\[bfnrt])' . $root . '(\\\\{2})(' . $alternatives . ')\1';

        return $this->patterns[$key] = '/(?|' . $plain . '|' . $escaped . ')/';
    }
}
