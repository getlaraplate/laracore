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
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Console\PermissionsRefreshCommand;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Livewire\Component;

/**
 * What the pages and the actions of the backoffice ask, answered with the permissions of the table.
 *
 * Filament asks an ability of the model (`viewAny`, `update`, ...) and lets everybody pass when nothing answers. Here
 * the answer is the permission the button of the list asks for the same operation, `{connection}.{table}.{operation}`.
 * A policy that has a method for the ability answers in its place.
 *
 * It speaks only while Laraplate's panel serves the request, and only for the models of the application and of its
 * modules: everywhere else, and for any other ability, the gate goes on as if it were not there.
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

        if ($operation === null || ! $user instanceof User || ! is_string($model) || ! self::servesTheRequest() || ! self::isModelOfTheProject($model)) {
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

        return self::holds($user, $permission);
    }

    /**
     * Makes the actions that tie a record to its owner ask for the record they write: Filament asks them nothing but
     * whether the relation manager is read-only. Attaching writes the owner, associating writes the other record.
     */
    public static function governRelationActions(): void
    {
        foreach ([AttachAction::class, DetachAction::class, DetachBulkAction::class] as $action) {
            $action::configureUsing(static fn (Action $action): Action => $action->authorize(
                static fn (Component $livewire): bool => $livewire instanceof RelationManager
                    && self::mayTie($livewire, $action, $livewire->getOwnerRecord()),
            ));
        }

        foreach ([AssociateAction::class, DissociateAction::class, DissociateBulkAction::class] as $action) {
            $action::configureUsing(static fn (Action $action): Action => $action->authorize(
                static function (Component $livewire) use ($action): bool {
                    if (! $livewire instanceof RelationManager) {
                        return false;
                    }

                    $record = $action->getRecord();

                    return self::mayTie($livewire, $action, $record instanceof Model ? $record : $livewire->getRelationship()->getModel());
                },
            ));
        }
    }

    private static function mayTie(RelationManager $manager, Action $action, Model $written): bool
    {
        // What Filament asks by itself comes first: a read-only manager, or the answer the manager gives in its place.
        return ($manager->getDefaultActionAuthorizationResponse($action)?->allowed() ?? true)
            && get_authorization_response('update', $written)->allowed();
    }

    private static function servesTheRequest(): bool
    {
        $panel = Filament::getCurrentPanel();

        return $panel !== null && $panel->getId() === config('laraplate.panel.id', 'admin');
    }

    /**
     * A model `permission:refresh` knows, or one that extends it.
     *
     * @phpstan-assert-if-true class-string<Model> $class
     */
    private static function isModelOfTheProject(string $class): bool
    {
        if (! is_subclass_of($class, Model::class)) {
            return false;
        }

        return once(static fn (): bool => array_intersect([$class, ...array_values(class_parents($class))], models()) !== []);
    }

    /**
     * Asked once per request: a list asks the same for each of its rows. The user is part of the key.
     */
    private static function holds(User $user, string $permission): bool
    {
        return once(static fn (): bool => $user->can($permission));
    }
}
