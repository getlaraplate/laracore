<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use PhpToken;

/**
 * Finds the items of the array a configuration file returns, in its source, so that the install command can show
 * and replace one item and leave every other byte of the file as it is. It reads tokens, never runs the file.
 *
 * Only string keys are found, and only in a file whose first top-level `return` returns a `[...]` array. Offsets
 * are in bytes, as `PhpToken` gives them: the string functions take the `8bit` encoding.
 */
final readonly class PhpArraySource
{
    /**
     * @var array<int, PhpToken>
     */
    private array $tokens;

    public function __construct(public string $code)
    {
        $this->tokens = PhpToken::tokenize($code);
    }

    /**
     * Whether the file returns an array literal this class can read.
     */
    public function readable(): bool
    {
        return $this->returnedArray() !== null;
    }

    /**
     * The source of the item the key path names, from its key to the end of its value, without the comma.
     *
     * @param  non-empty-list<string>  $path
     */
    public function itemText(array $path): ?string
    {
        $range = $this->itemRange($path);

        return $range === null ? null : mb_substr($this->code, $range[0], $range[1] - $range[0], '8bit');
    }

    /**
     * The item's source with every class the file imports written fully qualified, so that the text keeps its
     * meaning when it is copied into a file with other `use` statements.
     *
     * @param  non-empty-list<string>  $path
     */
    public function qualifiedItemText(array $path): ?string
    {
        $text = $this->itemText($path);

        if ($text === null) {
            return null;
        }

        $imports = $this->imports();
        $tokens = PhpToken::tokenize('<?php ' . $text);
        $qualified = '';

        foreach ($tokens as $index => $token) {
            if ($index === 0) {
                continue;
            }

            $previous = $tokens[$index - 1];
            $isClassName = $token->is(T_STRING)
                && isset($imports[$token->text])
                && ! $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR]);
            $qualified .= $isClassName ? '\\' . $imports[$token->text] : $token->text;
        }

        return $qualified;
    }

    /**
     * The byte range of the item the key path names: its start and its end, exclusive.
     *
     * @param  non-empty-list<string>  $path
     * @return array{0: int, 1: int}|null
     */
    public function itemRange(array $path): ?array
    {
        $open = $this->returnedArray();
        $item = null;

        foreach ($path as $key) {
            if ($open === null) {
                return null;
            }

            $item = $this->items($open)['items'][$key] ?? null;

            if ($item === null) {
                return null;
            }

            $open = $this->tokens[$item['value']]->text === '[' ? $item['value'] : null;
        }

        return [$this->tokens[$item['start']]->pos, $this->offsetAfter($item['end'])];
    }

    /**
     * Where an item can be added at the end of the returned array: the offset just after its last item, and
     * whether a comma must be written first.
     *
     * @return array{0: int, 1: bool}|null
     */
    public function endOfReturnedArray(): ?array
    {
        $open = $this->returnedArray();

        if ($open === null) {
            return null;
        }

        $last = $this->previousSignificant($this->items($open)['close'] ?? $open + 1);

        return [$this->offsetAfter($last), $last !== $open && $this->tokens[$last]->text !== ','];
    }

    /**
     * The classes the file imports with top-level `use` statements, keyed by the name they are used under.
     *
     * @return array<string, string>
     */
    private function imports(): array
    {
        preg_match_all('/^use\s+\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $this->code, $matches, PREG_SET_ORDER);
        $imports = [];

        foreach ($matches as $match) {
            $alias = $match[2] ?? mb_substr($match[1], (int) mb_strrpos('\\' . $match[1], '\\'));
            $imports[$alias] = $match[1];
        }

        return $imports;
    }

    /**
     * The index of the `[` that the first top-level `return` returns.
     */
    private function returnedArray(): ?int
    {
        $depth = 0;

        foreach ($this->tokens as $index => $token) {
            if ($this->opens($token)) {
                $depth++;
            } elseif ($this->closes($token)) {
                $depth--;
            } elseif ($depth === 0 && $token->is(T_RETURN)) {
                $next = $this->nextSignificant($index + 1);

                return $next !== null && $this->tokens[$next]->text === '[' && $this->items($next)['close'] !== null ? $next : null;
            }
        }

        return null;
    }

    /**
     * The keyed items of the array opened at `$open`, as token indexes, and the index of its closing bracket.
     *
     * @return array{items: array<string, array{start: int, end: int, value: int}>, close: int|null}
     */
    private function items(int $open): array
    {
        $items = [];
        $index = $open + 1;
        $count = count($this->tokens);

        while (($start = $this->nextSignificant($index)) !== null) {
            if ($this->tokens[$start]->text === ']') {
                return ['items' => $items, 'close' => $start];
            }

            $depth = 0;
            $arrow = null;
            $end = $start;

            for ($index = $start; $index < $count; $index++) {
                $token = $this->tokens[$index];

                if ($depth === 0 && ($token->text === ',' || $token->text === ']')) {
                    break;
                }

                if ($this->opens($token)) {
                    $depth++;
                } elseif ($this->closes($token)) {
                    $depth--;
                } elseif ($depth === 0 && $arrow === null && $token->is(T_DOUBLE_ARROW)) {
                    $arrow = $index;
                }

                if (! $token->isIgnorable()) {
                    $end = $index;
                }
            }

            $value = $arrow === null ? null : $this->nextSignificant($arrow + 1);

            if ($arrow !== null && $value !== null && $this->tokens[$start]->is(T_CONSTANT_ENCAPSED_STRING) && $arrow === $this->nextSignificant($start + 1)) {
                $items[mb_substr($this->tokens[$start]->text, 1, -1)] = ['start' => $start, 'end' => $end, 'value' => $value];
            }

            if ($index >= $count) {
                break;
            }

            if ($this->tokens[$index]->text === ']') {
                return ['items' => $items, 'close' => $index];
            }

            $index++;
        }

        return ['items' => $items, 'close' => null];
    }

    private function nextSignificant(int $from): ?int
    {
        for ($index = $from, $count = count($this->tokens); $index < $count; $index++) {
            if (! $this->tokens[$index]->isIgnorable()) {
                return $index;
            }
        }

        return null;
    }

    private function previousSignificant(int $before): int
    {
        for ($index = $before - 1; $index > 0; $index--) {
            if (! $this->tokens[$index]->isIgnorable()) {
                return $index;
            }
        }

        return 0;
    }

    private function offsetAfter(int $index): int
    {
        return $this->tokens[$index]->pos + mb_strlen($this->tokens[$index]->text, '8bit');
    }

    private function opens(PhpToken $token): bool
    {
        return in_array($token->text, ['[', '(', '{'], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE]);
    }

    private function closes(PhpToken $token): bool
    {
        return in_array($token->text, [']', ')', '}'], true);
    }
}
