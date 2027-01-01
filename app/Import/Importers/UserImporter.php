<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Importers;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Import\Contracts\EntityImporterInterface;
use Laraplate\Core\Import\Contracts\ModelAwareEntityImporterInterface;
use Laraplate\Core\Import\Enums\ImportRowOutcome;
use Laraplate\Core\Import\Exceptions\RowImportException;
use Laraplate\Core\Import\Support\ImportRowContext;
use Laraplate\Core\Import\Support\RecordOriginRegistry;
use Laraplate\Core\Import\ValueObjects\ExternalRecordIdentity;
use Laraplate\Core\Import\ValueObjects\ImportField;
use Laraplate\Core\Models\User;
use Laraplate\Core\Observers\UserObserver;
use Override;

/**
 * Reference {@see EntityImporterInterface} for a Core entity: bulk-imports users by
 * email. It doubles as the worked example a module importer mirrors — validate the
 * mapped row, upsert idempotently (email is the identity), stamp provenance in
 * `core_record_origins`, and report the create/update outcome.
 *
 * A row with no password creates the user with a random one, so imported accounts
 * exist and reset their password rather than being importable with a blank secret.
 *
 * A username is public, so it never comes from the email. A new user keeps the
 * username its row gives when no user holds it; otherwise {@see UserObserver}
 * gives it the one the name makes, as {@see UsernameBackfill} does: the slug of
 * the name, suffixed with the id on a clash.
 */
final readonly class UserImporter implements ModelAwareEntityImporterInterface
{
    public function __construct(private RecordOriginRegistry $origins) {}

    #[Override]
    public function key(): string
    {
        return 'core.user';
    }

    #[Override]
    public function label(): string
    {
        return 'Users';
    }

    /**
     * @return class-string<User>
     */
    #[Override]
    public function targetModel(): string
    {
        return User::class;
    }

    /**
     * @return list<ImportField>
     */
    #[Override]
    public function fields(): array
    {
        return [
            new ImportField('name', 'Name', required: true),
            new ImportField('email', 'Email', required: true, aliases: ['e-mail', 'mail']),
            new ImportField('username', 'Username', aliases: ['user', 'login']),
            new ImportField('password', 'Password'),
        ];
    }

    /**
     * @param  array<string, string>  $row
     */
    #[Override]
    public function import(array $row, ImportRowContext $context): ImportRowOutcome
    {
        $name = mb_trim($row['name'] ?? '');
        $email = mb_trim($row['email'] ?? '');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email],
            ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email']],
        );

        if ($validator->fails()) {
            throw RowImportException::withErrors($validator->errors()->messages());
        }

        $user = User::query()->where('email', $email)->first();
        $outcome = $user instanceof User ? ImportRowOutcome::Updated : ImportRowOutcome::Created;
        $user ??= new User(['email' => $email]);

        $user->name = $name;

        if (! $user->exists) {
            $user->setAttribute('username', $this->providedUsername($user, $row['username'] ?? ''));
        }

        $password = $row['password'] ?? '';

        if ($password !== '') {
            $this->assertPasswordFollowsTheRules($user, $password);
            $user->password = $password;
        } elseif (! $user->exists) {
            $user->password = Str::password(24);
        }

        $user->save();

        $this->origins->register(
            $user,
            new ExternalRecordIdentity($context->sourceKey(), $email, hash('sha256', (string) json_encode($row))),
            $context->session->original_filename,
        );

        return $outcome;
    }

    /**
     * The model hashes the password when it is set, so its rules are asked here, on what the row holds.
     *
     * @throws RowImportException
     */
    private function assertPasswordFollowsTheRules(User $user, string $password): void
    {
        $rules = $user->getOperationRules($user->exists ? 'update' : 'create');
        $validator = Validator::make(['password' => $password], ['password' => $rules['password'] ?? []]);

        if ($validator->fails()) {
            /** @var list<string> $messages */
            $messages = $validator->errors()->get('password');

            throw RowImportException::withErrors(['password' => $messages]);
        }
    }

    /**
     * The username the row gives, when it gives one no user holds; null otherwise,
     * so that the observer derives it from the name.
     */
    private function providedUsername(User $user, string $provided): ?string
    {
        $username = mb_trim($provided);

        if ($username === '' || ! new UsernameBackfill($user->getConnection())->isFree($user->getTable(), $username)) {
            return null;
        }

        return $username;
    }
}
