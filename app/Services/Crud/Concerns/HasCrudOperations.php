<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Casts\ListRequestData;

/**
 * @template TModel of Model
 */
trait HasCrudOperations
{
    // private array $preparedQueries = [];

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    protected function listByPagination(Builder $query, ListRequestData $filters, int $totalRecords): Collection
    {
        $per_page = $filters->to - $filters->from + 1;

        // Look-ahead mode: with the exact total skipped (`totals=false`), over-fetch
        // by one row so the caller can tell whether a further page exists without a
        // separate COUNT(*). The extra row is trimmed by the caller.
        $take = $filters->totals ? $per_page : $per_page + 1;
        $offset = $filters->from - 1;

        if ($filters->totals) {
            $end = min($offset + $per_page, $totalRecords);
            $tail_offset = $totalRecords - $end;

            $reversed = $offset < $end && $tail_offset < $offset ? $this->reversedQuery($query) : null;

            if ($reversed instanceof Builder) {
                return $reversed->skip($tail_offset)->take($end - $offset)->get()->reverse()->values();
            }
        }

        $query->skip($offset)->take($take);

        return $query->get();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    protected function listByFromTo(Builder $query, ListRequestData $filters, int $totalRecords): Collection
    {
        $query->skip($filters->from - 1);

        if ($filters->to !== null) {
            $query->take($filters->to - $filters->from + 1);
        }

        return $query->get();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>|int
     */
    protected function listByOthers(Builder $query, ListRequestData $filters, int $totalRecords): Collection|int
    {
        if (isset($filters->limit)) {
            $query->take($filters->take);
        }

        return $filters->count ? $totalRecords : $query->get();
    }

    // protected function applyFilters(Builder $query, array $filters): void
    // {
    //     $queryKey = $this->getQueryKey($query, $filters);

    //     if (isset($this->preparedQueries[$queryKey])) {
    //         $query->mergeBindings($this->preparedQueries[$queryKey]);

    //         return;
    //     }

    //     $query->where(function ($q) use ($filters): void {
    //         foreach ($filters as $field => $filter) {
    //             if (! isset($filter['value'])) {
    //                 continue;
    //             }

    //             if ($filter['value'] === '') {
    //                 continue;
    //             }
    //             $this->applyFilter($q, $field, $filter);
    //         }
    //     });

    //     $this->preparedQueries[$queryKey] = $query->getBindings();

    //     // Limita la dimensione della cache per evitare memory leaks
    //     if (count($this->preparedQueries) > 100) {
    //         array_shift($this->preparedQueries);
    //     }
    // }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int,array{field:string,direction?:'asc'|'desc'}>  $sorts
     */
    protected function applySorting(Builder $query, array $sorts): void
    {
        foreach ($sorts as $sort) {
            $query->orderBy($sort['field'], $sort['direction'] ?? 'asc');
        }
    }

    protected function getCacheKey(Model $model, array $params): string
    {
        return sprintf(
            'crud:%s:%s:%s',
            $model->getTable(),
            md5(json_encode($params)),
            auth()->id() !== null ? (string) auth()->id() : 'guest',
        );
    }

    /**
     * A copy of the query with every order reversed, so that a page in the second half of a counted listing is read
     * from the end with a small offset instead of skipping most of the rows. The engine walks the same index
     * backwards, or keeps a smaller top-N heap when no index serves the order, and the caller reverses the fetched
     * page back.
     *
     * The global scopes are applied to the copy first and then dropped from it, so that the orders they add (the
     * default order of a model, the primary key that ends every list, {@see \Laraplate\Core\Services\Crud\QueryBuilder})
     * are reversed with the others and not added again when it runs. The reversed order returns the same rows only when
     * the order is total: without the primary key among its keys, with a raw order, a union or a join (which can
     * repeat a key), the copy is not made and the query keeps the forward offset.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>|null
     */
    private function reversedQuery(Builder $query): ?Builder
    {
        $model = $query->getModel();
        $key_name = $model->getKeyName();

        if (! is_string($key_name) || $key_name === '') {
            return null;
        }

        $scoped = (clone $query)->applyScopes()->withoutGlobalScopes();
        $base = $scoped->getQuery();

        if ($base->orders === null || $base->orders === [] || $base->unions !== null || $base->joins !== null) {
            return null;
        }

        $key_columns = [$key_name, $model->getQualifiedKeyName()];
        $has_key = false;
        $reversed = [];

        foreach ($base->orders as $order) {
            if (! isset($order['column'], $order['direction'])) {
                return null;
            }

            $has_key = $has_key || (is_string($order['column']) && in_array($order['column'], $key_columns, true));
            $order['direction'] = mb_strtolower((string) $order['direction']) === 'desc' ? 'asc' : 'desc';
            $reversed[] = $order;
        }

        if (! $has_key) {
            return null;
        }

        $base->orders = $reversed;

        return $scoped;
    }

    /**
     * removes non fillable request values from model.
     *
     * @param  array<string,mixed>  $values
     * @return array<int,string>
     */
    private function removeNonFillableProperties(Model $model, array &$values): array
    {
        $fillables = $model->getFillable();
        $discarder_values = [];

        if ($fillables !== []) {
            foreach (array_keys($values) as $property) {
                if (in_array($property, $fillables, true)) {
                    continue;
                }

                $discarder_values[] = sprintf("Discarder '%s', because is not a fillable property", $property);
                unset($values[$property]);
            }
        }

        return $discarder_values;
    }

    /**
     * @template TItem
     *
     * @param  Collection<int,TItem>  $data
     * @param  array<int,string>  $groupBy
     */
    private function applyGroupBy(Collection &$data, array $groupBy): Collection
    {
        if ($groupBy === []) {
            return $data;
        }

        /** @psalm-suppress InvalidTemplateParam */
        return $data->groupBy($groupBy);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function applyFilter(Builder $query, string $field, array $filter): void
    {
        $value = $filter['value'];
        $operator = $filter['operator'] ?? '=';

        match ($operator) {
            'like' => $query->where($field, 'like', sprintf('%%%s%%', $value)),
            'in' => $query->whereIn($field, (array) $value),
            'between' => $query->whereBetween($field, (array) $value),
            default => $query->where($field, $operator, $value),
        };
    }
}
