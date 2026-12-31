<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laraplate\Core\Models\User;

/**
 * Who a password sign in asks for: the username when the request has one, else the email.
 *
 * The credentials provider looks the account up with it and the `login` limiter counts it. Both read it here, so an
 * attempt is always counted against the account it tries.
 */
final readonly class LoginIdentifier
{
    /**
     * @param  'email'|'username'  $column  the users column that holds the identifier
     * @param  string|null  $value  null when the request names nobody: nothing, or something no account can be called
     */
    private function __construct(
        public string $column,
        public ?string $value,
    ) {}

    /**
     * `input()`, never `get()`: the body wins over the query string for every reader.
     */
    public static function fromRequest(Request $request): self
    {
        $username = $request->input('username');

        return filled($username)
            ? new self('username', self::readable($username))
            : new self('email', self::readable($request->input('email')));
    }

    /**
     * The key attempts are counted under, for one address. A request that names nobody is counted for its address
     * alone.
     */
    public function throttleKey(?string $address): string
    {
        return self::fold($this->value ?? '') . '|' . $address;
    }

    /**
     * Whether attempts on this account are counted under the key of what was typed. A database may match more
     * spellings than the key folds (MySQL and MariaDB hold a one in a circle equal to 1): a password tried under
     * such a spelling would not count against the account, so it must not be able to succeed.
     */
    public function countsAgainst(User $user): bool
    {
        $stored = $user->getAttribute($this->column);

        return $this->value !== null && is_string($stored) && self::fold($stored) === self::fold($this->value);
    }

    /**
     * One spelling for the case, the accents, the spaces and the invisible characters a database may ignore. The case
     * goes first: Fortify lowercases the email after the limiter read it, and some capitals are transliterated
     * differently from their small letter.
     */
    private static function fold(string $value): string
    {
        $spelling = Str::lower(Str::transliterate(Str::lower($value), ''));

        return (string) preg_replace('/[^\x21-\x7E]+/', '', $spelling);
    }

    /**
     * Text a database can look up. A number is what a JSON client may send for a numeric username.
     */
    private static function readable(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value) || blank($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return null;
        }

        return $value;
    }
}
