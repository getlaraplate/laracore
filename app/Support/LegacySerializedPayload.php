<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use UnexpectedValueException;

/**
 * Rewrites the old class names inside a PHP-serialized value, so that it unserializes to the classes under the new
 * root with all of its state.
 *
 * The legacy alias alone is not enough for a serialized object: PHP stores a private property under a key that
 * names the declaring class (`\0<class>\0<property>`), and once the old name is an alias that key matches
 * no property, so the property stays uninitialized. This walks the serialize format token by token and rewrites:
 *
 * - the class of `O:` objects, `C:` custom-serialized objects (their data is kept as it is) and `E:` enum cases;
 * - the class part of private property keys (`\0<class>\0<name>`); the protected marker `\0*\0` stays;
 * - `s:` and `S:` strings, keys included, that are a whole class name, such as the class SerializesModels keeps for
 *   a model; text that only mentions a name is kept.
 *
 * Every length prefix is recomputed in bytes, and a rewritten `S:` string is written back as `s:`. A name is
 * rewritten only when LegacyModuleNamespace would forward it, so an application module named like a Laraplate one
 * keeps its names. A string is never parsed as nested serialized data: a signed closure would fail its signature.
 *
 * Anything this cannot parse in full, trailing bytes included, is returned unchanged, so unserialize() behaves as it
 * did without this. While no Laraplate module has left the old root it returns every value unchanged.
 *
 * Lengths in the format count bytes, so every string function here runs with the `8bit` encoding.
 */
final readonly class LegacySerializedPayload
{
    /**
     * Nesting deeper than this is not parsed; unserialize() stops at 4096 by default too.
     */
    private const int MAX_DEPTH = 4096;

    /**
     * The encoding that makes the multibyte string functions count bytes, as the serialize format does.
     */
    private const string BYTES = '8bit';

    /**
     * A fully qualified class name without a leading separator.
     */
    private const string CLASS_NAME = '/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)+\z/';

    public function __construct(private LegacyModuleNamespace $namespace) {}

    /**
     * Rewrites every old class name inside a serialized value to its new name; anything unparseable comes back as is.
     */
    public function forward(string $serialized): string
    {
        if (! str_contains($serialized, LegacyModuleNamespace::OLD_ROOT) || ! $this->namespace->appliesToAny()) {
            return $serialized;
        }

        try {
            $offset = 0;
            $forwarded = $this->value($serialized, $offset, 0);
        } catch (UnexpectedValueException) {
            return $serialized;
        }

        return $offset === mb_strlen($serialized, self::BYTES) ? $forwarded : $serialized;
    }

    /**
     * Reads the value that starts at the offset and returns it with its class names forwarded.
     *
     * @throws UnexpectedValueException
     */
    private function value(string $serialized, int &$offset, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new UnexpectedValueException('Serialized value nested too deep.');
        }

        $start = $offset;

        return match ($serialized[$offset] ?? '') {
            'N' => $this->literal($serialized, $offset, 'N;'),
            'b' => $this->scalar($serialized, $offset, '/\A[01]\z/'),
            'i' => $this->scalar($serialized, $offset, '/\A[+-]?\d+\z/'),
            'd' => $this->scalar($serialized, $offset, '/\A(?:[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|-?INF|NAN)\z/'),
            'r', 'R' => $this->scalar($serialized, $offset, '/\A\d+\z/'),
            's', 'S' => $this->string($serialized, $offset, $start),
            'a' => $this->array($serialized, $offset, $depth),
            'O' => $this->object($serialized, $offset, $depth),
            'C' => $this->custom($serialized, $offset),
            'E' => $this->enum($serialized, $offset),
            default => throw new UnexpectedValueException('Unknown serialized token.'),
        };
    }

    /**
     * @throws UnexpectedValueException
     */
    private function literal(string $serialized, int &$offset, string $literal): string
    {
        if ($literal !== mb_substr($serialized, $offset, mb_strlen($literal, self::BYTES), self::BYTES)) {
            throw new UnexpectedValueException('Unexpected bytes in serialized value.');
        }

        $offset += mb_strlen($literal, self::BYTES);

        return $literal;
    }

    /**
     * A `<type>:<value>;` token, kept as it is once its value matches the pattern.
     *
     * @throws UnexpectedValueException
     */
    private function scalar(string $serialized, int &$offset, string $pattern): string
    {
        $start = $offset;
        $offset++;
        $this->literal($serialized, $offset, ':');
        $end = mb_strpos($serialized, ';', $offset, self::BYTES);

        if ($end === false || preg_match($pattern, mb_substr($serialized, $offset, $end - $offset, self::BYTES)) !== 1) {
            throw new UnexpectedValueException('Malformed serialized scalar.');
        }

        $offset = $end + 1;

        return mb_substr($serialized, $start, $offset - $start, self::BYTES);
    }

    /**
     * An `s:` or `S:` token; a string that is a whole old class name, or a private key naming one, is forwarded.
     *
     * @throws UnexpectedValueException
     */
    private function string(string $serialized, int &$offset, int $start): string
    {
        $value = $this->stringValue($serialized, $offset);
        $forwarded = $this->forwardString($value);

        return $forwarded === $value ? mb_substr($serialized, $start, $offset - $start, self::BYTES) : $this->encodeString($forwarded);
    }

    /**
     * Reads an `s:` or `S:` token and returns its bytes, with the escapes of `S:` decoded.
     *
     * @throws UnexpectedValueException
     */
    private function stringValue(string $serialized, int &$offset): string
    {
        $escaped = ($serialized[$offset] ?? '') === 'S';
        $offset++;
        $this->literal($serialized, $offset, ':');
        $length = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':"');
        $value = $escaped ? $this->unescape($serialized, $offset, $length) : $this->bytes($serialized, $offset, $length);
        $this->literal($serialized, $offset, '";');

        return $value;
    }

    /**
     * Decodes the body of an `S:` string: a backslash and two hex digits stand for one byte.
     *
     * @throws UnexpectedValueException
     */
    private function unescape(string $serialized, int &$offset, int $length): string
    {
        $value = '';

        while ($length > mb_strlen($value, self::BYTES)) {
            $byte = $serialized[$offset] ?? throw new UnexpectedValueException('Serialized string ends early.');

            if ($byte !== '\\') {
                $value .= $byte;
                $offset++;

                continue;
            }

            $hex = mb_substr($serialized, $offset + 1, 2, self::BYTES);

            if (mb_strlen($hex, self::BYTES) !== 2 || ! ctype_xdigit($hex)) {
                throw new UnexpectedValueException('Malformed escape in serialized string.');
            }

            $value .= (string) hex2bin($hex);
            $offset += 3;
        }

        return $value;
    }

    /**
     * An `a:<count>:{...}` token: keys and values in turn.
     *
     * @throws UnexpectedValueException
     */
    private function array(string $serialized, int &$offset, int $depth): string
    {
        $offset++;
        $this->literal($serialized, $offset, ':');
        $count = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':{');

        return 'a:' . $count . ':{' . $this->members($serialized, $offset, $count, $depth) . '}';
    }

    /**
     * An `O:<length>:"<class>":<count>:{...}` token: the class, then property keys and values in turn.
     *
     * @throws UnexpectedValueException
     */
    private function object(string $serialized, int &$offset, int $depth): string
    {
        $class = $this->forwardClass($this->className($serialized, $offset));
        $this->literal($serialized, $offset, ':');
        $count = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':{');

        return 'O:' . mb_strlen($class, self::BYTES) . ':"' . $class . '":' . $count . ':{' . $this->members($serialized, $offset, $count, $depth) . '}';
    }

    /**
     * A `C:<length>:"<class>":<length>:{<data>}` token: the class is forwarded, the data the class wrote is kept.
     *
     * @throws UnexpectedValueException
     */
    private function custom(string $serialized, int &$offset): string
    {
        $class = $this->forwardClass($this->className($serialized, $offset));
        $this->literal($serialized, $offset, ':');
        $length = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':{');
        $data = $this->bytes($serialized, $offset, $length);
        $this->literal($serialized, $offset, '}');

        return 'C:' . mb_strlen($class, self::BYTES) . ':"' . $class . '":' . $length . ':{' . $data . '}';
    }

    /**
     * An `E:<length>:"<class>:<case>";` token.
     *
     * @throws UnexpectedValueException
     */
    private function enum(string $serialized, int &$offset): string
    {
        $offset++;
        $this->literal($serialized, $offset, ':');
        $length = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':"');
        $value = $this->bytes($serialized, $offset, $length);
        $this->literal($serialized, $offset, '";');
        $separator = mb_strpos($value, ':', 0, self::BYTES);

        if ($separator === false) {
            throw new UnexpectedValueException('Serialized enum case without a case name.');
        }

        $value = $this->forwardClass(mb_substr($value, 0, $separator, self::BYTES)) . mb_substr($value, $separator, null, self::BYTES);

        return 'E:' . mb_strlen($value, self::BYTES) . ':"' . $value . '";';
    }

    /**
     * Reads the `<type>:<length>:"<class>"` head of an object token and returns the class.
     *
     * @throws UnexpectedValueException
     */
    private function className(string $serialized, int &$offset): string
    {
        $offset++;
        $this->literal($serialized, $offset, ':');
        $length = $this->length($serialized, $offset);
        $this->literal($serialized, $offset, ':"');
        $class = $this->bytes($serialized, $offset, $length);
        $this->literal($serialized, $offset, '"');

        return $class;
    }

    /**
     * The members of an array or an object up to its closing brace: each key an integer or a string, then a value.
     *
     * @throws UnexpectedValueException
     */
    private function members(string $serialized, int &$offset, int $count, int $depth): string
    {
        $members = '';

        for ($index = 0; $index < $count; $index++) {
            $members .= match ($serialized[$offset] ?? '') {
                'i' => $this->scalar($serialized, $offset, '/\A[+-]?\d+\z/'),
                's', 'S' => $this->string($serialized, $offset, $offset),
                default => throw new UnexpectedValueException('Serialized key is neither an integer nor a string.'),
            };
            $members .= $this->value($serialized, $offset, $depth + 1);
        }

        $this->literal($serialized, $offset, '}');

        return $members;
    }

    /**
     * Reads the unsigned decimal length or count at the offset.
     *
     * @throws UnexpectedValueException
     */
    private function length(string $serialized, int &$offset): int
    {
        $digits = strspn($serialized, '0123456789', $offset);

        if ($digits === 0 || $digits > 18) {
            throw new UnexpectedValueException('Malformed serialized length.');
        }

        $length = (int) mb_substr($serialized, $offset, $digits, self::BYTES);
        $offset += $digits;

        return $length;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function bytes(string $serialized, int &$offset, int $length): string
    {
        if ($offset + $length > mb_strlen($serialized, self::BYTES)) {
            throw new UnexpectedValueException('Serialized string ends early.');
        }

        $bytes = mb_substr($serialized, $offset, $length, self::BYTES);
        $offset += $length;

        return $bytes;
    }

    private function encodeString(string $value): string
    {
        return 's:' . mb_strlen($value, self::BYTES) . ':"' . $value . '";';
    }

    /**
     * Forwards a private property key's class, or a string that is a whole class name.
     */
    private function forwardString(string $value): string
    {
        if (str_starts_with($value, "\0")) {
            $end = mb_strpos($value, "\0", 1, self::BYTES);

            return $end === false ? $value : "\0" . $this->forwardClass(mb_substr($value, 1, $end - 1, self::BYTES)) . mb_substr($value, $end, null, self::BYTES);
        }

        return preg_match(self::CLASS_NAME, $value) === 1 ? $this->forwardClass($value) : $value;
    }

    private function forwardClass(string $class): string
    {
        return str_starts_with($class, LegacyModuleNamespace::OLD_ROOT . '\\') ? $this->namespace->forward($class) : $class;
    }
}
