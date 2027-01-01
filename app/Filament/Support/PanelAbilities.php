<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Support;

use function Filament\get_authorization_response;

use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Console\PermissionsRefreshCommand;
use Laraplate\Core\Filament\LaraplatePanel;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Support\PermissionName;
use Livewire\Component;

/**
 * What the pages and the actions of the backoffice ask, answered with the permissions of the table.
 *
 * Filament asks an ability of the model (`viewAny`, `update`, ...) and lets everybody pass when nothing answers. Here
 * the answer is the permission the button of the list asks for the same operation, `{connection}.{table}.{operation}`.
 * A policy that has a method for the ability answers in its place.
 *
 * It speaks while Laraplate's panel ({@see LaraplatePanel}) serves the request, for every model: one without
 * permissions of its own is the superadmin's. In another panel, and for any other ability, the gate goes on as if it
 * were not there.
 */
final class PanelAbilities
{
    /**
     * @var array<string, ActionEnum>
     */
    private const array OPERATIONS = [
        'viewAny' => ActionEnum::Select,
        'view' => ActionEnum::Select,
        'create' => ActionEnum::Insert,
        'replicate' => ActionEnum::Insert,
        'update' => ActionEnum::Update,
        'reorder' => ActionEnum::Update,
        'delete' => ActionEnum::Delete,
        'deleteAny' => ActionEnum::Delete,
        'restore' => ActionEnum::Restore,
        'restoreAny' => ActionEnum::Restore,
        'forceDelete' => ActionEnum::ForceDelete,
        'forceDeleteAny' => ActionEnum::ForceDelete,
    ];

    /**
     * For `Gate::before`: null leaves the ability to whoever answers next.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function answer(?User $user, string $ability, array $arguments = []): ?bool
    {
        $operation = self::OPERATIONS[$ability] ?? null;
        $subject = $arguments[0] ?? null;
        $model = $subject instanceof Model ? $subject::class : $subject;

        if ($operation === null || ! $user instanceof User || ! is_string($model) || ! is_subclass_of($model, Model::class) || ! self::servesTheRequest()) {
            return null;
        }

        $policy = Gate::getPolicyFor($model);

        if (is_object($policy) && method_exists($policy, $ability)) {
            return null;
        }

        // Without a bin a delete is for good, and that is the only permission the table has.
        if ($operation === ActionEnum::Delete && ! PermissionsRefreshCommand::canBeSoftDeleted($model)) {
            $operation = ActionEnum::ForceDelete;
        }

        // A dynamic model carries its own table: the class alone would name another one.
        $permission = $subject instanceof Model
            ? PermissionName::forModel($subject, $operation->value)
            : PermissionName::forClass($model, $operation->value);

        return self::holds($user, $permission) && resolve(PrivilegeGuard::class)->allows($subject instanceof Model ? $subject : $model, $operation->value);
    }

    /**
     * What a page, a widget or a button that is not Filament's asks: whether who is signed in may do this to the record,
     * or to the records of the class.
     *
     * @param  Model|class-string<Model>  $subject
     */
    public static function may(ActionEnum|string $operation, Model|string $subject): bool
    {
        $user = Auth::user();
        $operation = $operation instanceof ActionEnum ? $operation->value : $operation;

        return $user instanceof User
            && self::holds($user, $subject instanceof Model ? PermissionName::forModel($subject, $operation) : PermissionName::forClass($subject, $operation))
            && resolve(PrivilegeGuard::class)->allows($subject, $operation);
    }

    /**
     * What the pages about the installation ask, which no permission of a table is about.
     */
    public static function isSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /**
     * Whether the user holds the permission, also from a role above theirs. Asked once per request: a list asks the same
     * for each of its rows. The user is part of the key.
     */
    public static function holds(User $user, string $permission): bool
    {
        return once(static fn (): bool => resolve(AuthorizationService::class)->userHolds($user, $permission));
    }

    /**
     * What to add to the key of a cache filled from the query of a resource: the superadmin reads every row, the others
     * those their ACLs leave.
     */
    public static function keyOfTheReader(): string
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->isSuperAdmin() ? '_' . $user->id : '';
    }

    /**
     * Makes the actions that tie a record to its owner ask for the record they write: attaching writes the owner,
     * associating writes the other record. In a relation manager and in a page of related records alike.
     */
    public static function governRelationActions(): void
    {
        foreach ([AttachAction::class, DetachAction::class, DetachBulkAction::class] as $action) {
            $action::configureUsing(static fn (Action $action): Action => $action->authorize(
                static fn (Component $livewire): bool => ($livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords)
                    && self::mayTie($livewire, $action, $livewire->getOwnerRecord()),
            ));
        }

        foreach ([AssociateAction::class, DissociateAction::class, DissociateBulkAction::class] as $action) {
            $action::configureUsing(static fn (Action $action): Action => $action->authorize(
                static function (Component $livewire) use ($action): bool {
                    if (! $livewire instanceof RelationManager && ! $livewire instanceof ManageRelatedRecords) {
                        return false;
                    }

                    $record = $action->getRecord();

                    return self::mayTie($livewire, $action, $record instanceof Model ? $record : $livewire->getRelationship()->getModel());
                },
            ));
        }
    }

    private static function mayTie(RelationManager|ManageRelatedRecords $manager, Action $action, Model $written): bool
    {
        // What Filament asks by itself comes first: a read-only manager, or the answer the manager gives in its place.
        return ($manager->getDefaultActionAuthorizationResponse($action)?->allowed() ?? true)
            && get_authorization_response('update', $written)->allowed();
    }

    private static function servesTheRequest(): bool
    {
        return Filament::getCurrentPanel() instanceof LaraplatePanel;
    }
}
