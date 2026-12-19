<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laraplate\Core\Contracts\RestrictsCrudWrites;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Support\PermissionName;

/**
 * Says which rows of a page the caller may update or delete (spec 2026-12-14-row-abilities-in-lists-design.md).
 *
 * The answer is the one the write would give: the table permission, the model's own refusal of the operation and the
 * row ACL, the last one asked with the same `applyAclFiltersToQuery()` the write applies. It never speaks for a lock or
 * an approval, so a `true` is indicative: the write remains the authority.
 *
 * The cost of a page is one query by key per operation whose ACL has a row filter, and none otherwise, whatever the
 * size of the page.
 */
final readonly class RowAbilities
{
    public function __construct(private AuthorizationService $auth) {}

    /**
     * @param  list<'update'|'delete'>  $operations  Only these operations get a key in the answer
     * @param  list<int|string>  $pageKeys  The primary keys of the rows of the page
     * @return array<int|string, array<string, bool>> By primary key
     */
    public function for(Model $model, Request $request, array $operations, array $pageKeys): array
    {
        $answer = [];

        foreach ($pageKeys as $key) {
            $answer[$key] = [];
        }

        foreach ($operations as $operation) {
            $allowed = array_flip(array_map(strval(...), $this->allowedKeys($model, $request, $operation, $pageKeys)));

            foreach ($pageKeys as $key) {
                $answer[$key][$operation] = isset($allowed[(string) $key]);
            }
        }

        return $answer;
    }

    /**
     * @param  list<int|string>  $pageKeys
     * @return list<int|string>
     */
    private function allowedKeys(Model $model, Request $request, string $operation, array $pageKeys): array
    {
        if ($pageKeys === [] || ($model instanceof RestrictsCrudWrites && in_array($operation, $model->deniedCrudWrites(), true))) {
            return [];
        }

        $user = $this->auth->resolveUser($request);
        $permission = PermissionName::forModel($model, $operation);

        if (! $user instanceof User || ! $this->auth->userHolds($user, $permission)) {
            return [];
        }

        try {
            if (! $this->auth->hasRowAclFilters($model, $permission)) {
                return $pageKeys;
            }

            $query = $model->newQuery()->whereKey($pageKeys);
            $this->auth->applyAclFiltersToQuery($query, $permission);

            /** @var list<int|string> $surviving */
            return $query->pluck($model->getKeyName())->all();
        } catch (AuthorizationException) {
            return [];
        }
    }
}
