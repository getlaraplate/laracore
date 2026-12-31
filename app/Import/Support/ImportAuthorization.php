<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Authorization\PermissionDecisionMemo;
use Laraplate\Core\Authorization\PermissionExistenceMemo;
use Laraplate\Core\Authorization\ResolvingAuthorization;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Import\Exceptions\ImportNotAllowedException;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Support\PermissionName;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who may do what with an import. Importing an entity asks `insert` and `update` on its table, as the CRUD asks them;
 * a session is for its author and for a superadmin.
 *
 * An import always runs with the permissions its author holds at that moment, whoever launches it: nobody lends theirs
 * to a file somebody else uploaded. A session without an author does not run.
 */
final readonly class ImportAuthorization
{
    /**
     * The guard the permissions are asked on, in the SPA, in the backoffice and in the job: the one of the SPA, where
     * `permission:refresh` creates the permission of every table.
     */
    public const string GUARD = 'web';

    public function __construct(
        private EntityImporterRegistry $registry,
        private ImportTargetResolver $targets,
        private AuthorizationService $authorization,
        private PermissionRegistrar $permissions,
    ) {}

    public function mayImport(User $person, string $entity_key): bool
    {
        if ($person->isSuperAdmin()) {
            return true;
        }

        $model = $this->registry->has($entity_key) ? $this->targets->modelOf($this->registry->get($entity_key)) : null;

        return $model instanceof Model
            && $this->authorization->userHolds($person, PermissionName::forModel($model, ActionEnum::Insert->value), self::GUARD)
            && $this->authorization->userHolds($person, PermissionName::forModel($model, ActionEnum::Update->value), self::GUARD);
    }

    /**
     * @throws AuthorizationException
     */
    public function ensureMayImport(User $person, string $entity_key): void
    {
        throw_unless($this->mayImport($person, $entity_key), AuthorizationException::class, 'User not allowed to access this resource');
    }

    /**
     * Whether the session is for this person: theirs, or any one for a superadmin.
     */
    public function maySee(User $person, ImportSession $session): bool
    {
        return ($session->user_id !== null && $person->id === (int) $session->user_id) || $person->isSuperAdmin();
    }

    public function mayLaunch(User $person, ImportSession $session): bool
    {
        return $this->maySee($person, $session) && $this->mayImport($person, $session->entity_key);
    }

    /**
     * The person must be allowed to launch the import, and its author to have it run with their permissions.
     *
     * @throws AuthorizationException
     */
    public function ensureMayLaunch(User $person, ImportSession $session): void
    {
        throw_unless($this->mayLaunch($person, $session), AuthorizationException::class, 'User not allowed to access this resource');

        $this->author($session);
    }

    /**
     * The author of the session, read again with what they hold now. A worker remembers permissions from its previous
     * jobs, and only the shared cache is told when another process changes them.
     *
     * @throws ImportNotAllowedException when there is none, or they may not import the entity now
     */
    public function author(ImportSession $session): User
    {
        $this->permissions->clearPermissionsCollection();
        PermissionExistenceMemo::flush();
        PermissionDecisionMemo::flush();

        // Reading who the author is is part of the answer, not a read of the users table by the person of the request.
        $author = $session->user_id === null
            ? null
            : ResolvingAuthorization::resolve(static fn (): ?User => user_class()::query()->find($session->user_id));

        throw_unless($author instanceof User, ImportNotAllowedException::withoutAuthor());
        throw_unless($author->canAuthenticate() && $this->mayImport($author, $session->entity_key), ImportNotAllowedException::forAuthor());

        return $author;
    }
}
