<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud;

use BadMethodCallException;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes as EloquentSoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laraplate\Core\Approvals\PendingDeletionStrategy;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Authorization\RetrievedSelectGuard;
use Laraplate\Core\Cache\Repository as CacheRepository;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Casts\Column;
use Laraplate\Core\Casts\ColumnType;
use Laraplate\Core\Casts\CrudRequestData;
use Laraplate\Core\Casts\DetailRequestData;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\HistoryRequestData;
use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Casts\ManyRecordsData;
use Laraplate\Core\Casts\ModifyRequestData;
use Laraplate\Core\Casts\RelationFilter;
use Laraplate\Core\Casts\RevertRequestData;
use Laraplate\Core\Casts\SearchMode;
use Laraplate\Core\Casts\SearchRequestData;
use Laraplate\Core\Casts\SelectRequestData;
use Laraplate\Core\Casts\TreeRequestData;
use Laraplate\Core\Casts\WhereClause;
use Laraplate\Core\Contracts\IExtendableModel;
use Laraplate\Core\Contracts\IExtendsModel;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\IMountsRelatedAttributes;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Contracts\IValidatableModel;
use Laraplate\Core\Contracts\ProvidesFacetLabelSources;
use Laraplate\Core\Contracts\ProvidesSyncableRelations;
use Laraplate\Core\Contracts\RestrictsCrudWrites;
use Laraplate\Core\Enums\AggregateErrorCode;
use Laraplate\Core\Enums\ColumnKind;
use Laraplate\Core\Enums\TimeBucket;
use Laraplate\Core\Exceptions\AggregateException;
use Laraplate\Core\Exceptions\CrudWriteNotAllowedException;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Helpers\ModelKey;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Locking\LockIntent;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasClosureTable;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Disapproval;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Overrides\CustomSoftDeletingScope;
use Laraplate\Core\Search\Contracts\IAuthorizesSearchRehydration;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\Enums\SearchMode as SearchDepth;
use Laraplate\Core\Search\Extensions\ExtenderFilterTranslator;
use Laraplate\Core\Search\Extensions\ExtenderSearch;
use Laraplate\Core\Search\Extensions\ReadableExtenders;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Search\Services\ScoutSearchConstraintApplier;
use Laraplate\Core\Search\Services\SearchCostGuard;
use Laraplate\Core\Search\Support\DefaultSearchFilters;
use Laraplate\Core\Search\Support\RequestedLocale;
use Laraplate\Core\Search\Traits\Searchable;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\Aggregate\AggregateEngine;
use Laraplate\Core\Services\Crud\Aggregate\AggregateGroup;
use Laraplate\Core\Services\Crud\Aggregate\AggregateMeasure;
use Laraplate\Core\Services\Crud\Aggregate\AggregateQuery;
use Laraplate\Core\Services\Crud\Aggregate\AggregateResult;
use Laraplate\Core\Services\Crud\Aggregate\AggregateScope;
use Laraplate\Core\Services\Crud\Aggregate\CurrencyCheck;
use Laraplate\Core\Services\Crud\Concerns\HasCrudOperations;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcome;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcomeStatus;
use Laraplate\Core\Services\Crud\DTOs\CrudMeta;
use Laraplate\Core\Services\Crud\DTOs\CrudResult;
use Laraplate\Core\Services\Crud\DTOs\FacetLabelSource;
use Laraplate\Core\Services\Crud\DTOs\FacetPage;
use Laraplate\Core\Services\Crud\DTOs\FacetQuery;
use Laraplate\Core\Services\Crud\DTOs\FacetSort;
use Laraplate\Core\Services\Crud\DTOs\PaginationMode;
use Laraplate\Core\Services\ModificationVoteService;
use Laraplate\Core\SoftDeletes\SoftDeletes as CoreSoftDeletes;
use Laraplate\Core\Support\ColumnKinds;
use Laraplate\Core\Support\ComputedColumnGuard;
use Laraplate\Core\Support\CrudReadCaps;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Support\ReadableColumnGuard;
use Laraplate\Core\Support\RelationGuard;
use Laraplate\Core\Versioning\AggregateAnchors;
use Laraplate\Core\Versioning\Exceptions\MembershipConflictException;
use LogicException;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnexpectedValueException;

/**
 * CRUD Service - orchestrates CRUD operations with authorization and query building.
 *
 * This service uses:
 * - AuthorizationService: for permission checks and ACL filter injection
 * - QueryBuilder: for preparing Eloquent queries from request data
 *
 * The flow for read operations (list, detail, history, tree):
 * 1. ensurePermission() - verify user has permission for operation
 * 2. injectAclFilters() - inject ACL filters into request data
 * 3. prepareQuery() - build the query (filters now include ACLs)
 * 4. Execute query and return result
 */
class CrudService
{
    /** @phpstan-use HasCrudOperations<Model> */
    use HasCrudOperations;

    /**
     * Memoized "method requires parameters" checks, keyed by `class::method`.
     *
     * The reflection result depends only on the class + method signature, so it
     * is cached to avoid rebuilding a ReflectionMethod for every row when a
     * computed Method column is resolved over a collection.
     *
     * @var array<string, bool>
     */
    private static array $method_requires_parameters_cache = [];

    public function __construct(
        private readonly AuthorizationService $auth,
        private readonly QueryBuilder $query_builder,
        private readonly ?AdvancedSearchService $advanced_search = null,
        private readonly ?ScoutSearchConstraintApplier $search_constraint_applier = null,
        private readonly ?RelationAuthorizer $relation_authorizer = null,
        private readonly ?AggregateEngine $aggregate_engine = null,
    ) {}

    public function list(ListRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        // 1. Check permission
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // 2. The relations the request names obey their own permission, checked before the ACL
        //    filters join the request filters (an ACL names relations on its own authority).
        $this->authorizeRequestedRelations($requestData);

        // 3. Inject ACL filters into request (filters become: ACL AND user_filters)
        $this->auth->injectAclFilters($requestData, $permission_name);

        // 4. Build query (now includes ACL filters). Loaded relations and relation-count
        //    aggregates get the related entity's ACL, so neither a related row nor a
        //    `*_count` shows what the viewer is not permitted to see.
        $query = $model->newQuery();
        $readable = $this->readableExtenders($requestData);
        $readable?->constrain($query, $this->extenderAclApplier($requestData));
        $this->query_builder->prepareAuthorizedQuery($query, $requestData, $this->relationAuthorizer());

        if ($readable instanceof ReadableExtenders && $query->getQuery()->columns !== null) {
            // The upcast reads the type of each row: it is selected even when the request names its columns.
            $query->addSelect($model->qualifyColumn($readable->host->extensionTypeColumn()));
        }

        // When the full result set is materialized (no page, no from/to range, no
        // limit cap and not a count-only request), the total equals the number of
        // fetched rows, so the separate COUNT(*) round-trip is redundant.
        $is_full_get = $requestData->page === null
            && $requestData->from === null
            && ! isset($requestData->limit)
            && ! $requestData->count;

        // Paginated request that opted out of the exact total (`totals=false`): skip
        // the COUNT(*) entirely and rely on the over-fetched look-ahead row to report
        // whether a further page exists. Sort-agnostic, so it works for any ordering.
        $look_ahead = $requestData->page !== null
            && ! $requestData->totals
            && ! $requestData->count;

        $total_records = ($is_full_get || $look_ahead) ? 0 : $query->count();

        // The table-level select permission was ensured above and row-level ACL
        // filters are already baked into the query, so the per-row retrieved check is
        // redundant for this model; suppress it just for this class while hydrating.
        $data = RetrievedSelectGuard::without(
            $model::class,
            fn (): Collection|int => match (true) {
                $requestData->page !== null => $this->listByPagination($query, $requestData, $total_records),
                $requestData->from !== null => $this->listByFromTo($query, $requestData, $total_records),
                default => $this->listByOthers($query, $requestData, $total_records),
            },
        );

        if ($is_full_get && $data instanceof Collection) {
            $total_records = $data->count();
        }

        // Look-ahead: an over-fetched extra row proves a further page exists. Record
        // it, then trim back to the requested page size before anything else sees it.
        $has_more = null;

        if ($look_ahead && $data instanceof Collection) {
            $per_page = max(1, $requestData->pagination);
            $has_more = $per_page < $data->count();

            if ($has_more) {
                $data = $data->take($per_page)->values();
            }
        }

        $this->applyComputedMethods($data, $requestData);

        if ($readable instanceof ReadableExtenders && $data instanceof Collection) {
            $data = $this->upcastExtendedRows($readable, $data);
        }

        // The operations a client asked the page to answer per row (`abilities`): evaluated on the rows of the page
        // only, with two queries by key at most, and not at all for a grouped answer, whose rows are buckets, nor for a host list that includes extended rows, which are
        // upcast to their extenders and no longer carry the key of the host row the abilities would be asked about.
        $abilities = [];

        if ($requestData->abilities !== [] && $requestData->group_by === [] && ! $readable instanceof ReadableExtenders && $data instanceof Collection) {
            $abilities = $requestData->abilities;
            $this->attachRowAbilities($data, $requestData, $abilities);
        }

        // The number of records in the current page is the count of the fetched rows.
        // It must be captured before grouping, otherwise `applyGroupBy` would collapse
        // the collection into its group buckets and `currentRecords` would report the
        // number of groups instead of the number of records.
        $current_records = is_numeric($data) ? $data : $data->count();

        if ($requestData->group_by !== [] && $data instanceof Collection) {
            $data = $this->applyGroupBy($data, $requestData->group_by);
        }

        // A paginated (`page`) response advertises its counting mode explicitly so the
        // client can pick its footer; non-paginated responses leave it null.
        $mode = match (true) {
            $look_ahead => PaginationMode::Lookahead,
            $requestData->page !== null => PaginationMode::Counted,
            default => null,
        };

        $meta = new CrudMeta(
            totalRecords: $look_ahead ? null : $total_records,
            currentRecords: $current_records,
            currentPage: $requestData->page,
            totalPages: ($requestData->page !== null && ! $look_ahead) ? $requestData->calculateTotalPages($total_records) : null,
            pagination: $requestData->pagination,
            from: $requestData->from,
            to: $requestData->to,
            hasMore: $has_more,
            mode: $mode,
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
            abilities: $abilities,
        );

        return new CrudResult(
            data: $data,
            meta: $meta,
        );
    }

    /**
     * Per-facet value counts. Every requested column is treated as a facet dimension.
     *
     * For each facet value, `total` is the value distribution ignoring the request
     * filters, while `count` applies them minus the facet's own selection (so a facet
     * stays live as its values are toggled), reusing the list filter machinery. Results
     * are keyed by the facet's bare column name.
     *
     * @return array<string, list<array{value: mixed, total: int, count: int}>>
     */
    public function facetCounts(ListRequestData $base): array
    {
        $model = $base->model;

        $permission_name = $this->auth->ensurePermission(
            $base->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // The relations the request names (its filters included) obey their own permission, as in a list.
        // The columns of a facet request are facet fields of the main table, not relation paths.
        $this->authorizeRequestedRelations($base, include_columns: false);
        $names = array_map(static fn (Column $column): string => $column->name, array_values($base->columns));
        $this->authorizeNamedRelations($base, [...$names, ...array_map($this->facetKey(...), $names)]);

        foreach ($base->columns as $column) {
            ReadableColumnGuard::assertReadablePath($model, $this->facetKey($column->name));
        }

        $result = [];

        foreach ($base->columns as $column) {
            // Direct-column scope: the bare column name resolves against the model's
            // own table, regardless of any entity-qualified prefix on the request.
            $field = $this->facetKey($column->name);

            // Real base-table columns count with a portable SQL `GROUP BY` (no rows
            // hydrated into PHP); computed accessors have no column to group on, so
            // they fall back to plucking the values and counting them in memory.
            $is_real_column = $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $field);

            // A field that is not a column is read from each row as an attribute: it must not name a method,
            // which Eloquent would call on the row as if it were a relation.
            if (! $is_real_column) {
                $this->assertFacetValue($model, $field);
            }

            // Both universes stay within the ACL-visible rows: `total` ignores the
            // request filters but not the row-level ACL, `count` applies both.
            $total_query = $model->newQuery();
            $this->auth->applyAclFiltersToQuery($total_query, $permission_name);
            $totals = $this->columnValueCounts($total_query, $field, $is_real_column, $base->request);

            $count_query = $model->newQuery();
            $this->auth->applyAclFiltersToQuery($count_query, $permission_name);

            if ($base->filters instanceof FiltersGroup) {
                $relation_columns = [];
                $this->query_builder->applyFilters($count_query, $this->excludeFacetField($base->filters, $field), $relation_columns, $this->relationAuthorizer(), $base->request);
            }

            $counts = $this->columnValueCounts($count_query, $field, $is_real_column, $base->request);

            $result[$field] = $totals
                ->map(static fn (int $occurrences, mixed $value): array => [
                    'value' => $value,
                    'total' => $occurrences,
                    'count' => (int) ($counts[$value] ?? 0),
                ])
                ->values()
                ->all();
        }

        return $result;
    }

    /**
     * One open (high-cardinality) facet's value page: a SQL `GROUP BY` on the key
     * column, paginated, value-searchable and ordered by count or key, with the
     * double counter and the key≠label two-step.
     *
     * The heavy `total`/`count` counting stays a single grouped query on the
     * model's own connection (never an in-memory `group_by`, so it scales), and
     * display fields are resolved in a second bounded `whereIn` over just the
     * page's keys — so `GROUP BY` stays on one portable column and labelling is a
     * cheap round trip. `total` ignores the request filters (the value universe),
     * `count` applies them minus this facet's own selection (keeping it live), and
     * both stay within the ACL-visible rows.
     */
    public function facetValues(ListRequestData $base, FacetQuery $facet): FacetPage
    {
        $model = $base->model;

        $permission_name = $this->auth->ensurePermission(
            $base->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // The columns of a facet request are facet fields of the main table, not relation paths.
        $this->authorizeRequestedRelations($base, include_columns: false);
        $this->authorizeNamedRelations($base, $this->facetNames($facet));
        $this->assertReadableFacet($model, $facet);

        $to_one = $facet->relation === null ? $this->resolveToOneColumn($model, $facet->groupBy) : null;
        $this->assertFacetResolvable($model, $facet, $to_one);

        if ($facet->relation !== null) {
            return $this->facetRelationValues($base, $facet, $permission_name);
        }

        if ($to_one !== null) {
            return $this->facetRelatedColumnValues($base, $facet, $permission_name, $to_one);
        }

        $key = $this->facetKey($facet->groupBy);

        $filtered = $model->newQuery();
        $this->auth->applyAclFiltersToQuery($filtered, $permission_name);

        if ($base->filters instanceof FiltersGroup) {
            $relation_columns = [];
            $this->query_builder->applyFilters($filtered, $this->excludeFacetField($base->filters, $key), $relation_columns, $this->relationAuthorizer(), $base->request);
        }

        // The model's default ordering scope (e.g. `order_column`) is meaningless on an
        // aggregate and breaks `GROUP BY` under MySQL's only_full_group_by.
        $filtered_base = $filtered->toBase()->reorder();

        // A relation label (single-hop BelongsTo keyed by the group key) lets the
        // facet search and sort by the label instead of the raw key — resolved
        // without a join, so no column collides with the ACL/soft-delete scopes.
        $label_relation = $facet->labelField === null
            ? null
            : $this->resolveLabelRelation($model, $key, $facet->labelField);

        // The label is read on the related entity: its permission and ACL apply.
        $label_visible = $label_relation === null
            ? null
            : $this->visibleRelatedKeys($base->request, $model, $label_relation['related'], $label_relation['ownerKey']);

        if ($facet->search !== null) {
            if ($label_relation === null) {
                $filtered_base->where($key, 'like', '%' . $facet->search . '%');
            } elseif (isset($label_relation['translation'])) {
                // Translated label: the translation's foreign key is the group key.
                $translation = $label_relation['translation'];
                $matching_keys = $translation['model']->newQuery()
                    ->where($translation['column'], 'like', '%' . $facet->search . '%')
                    ->where('locale', $translation['locale'])
                    ->when($label_visible !== null, fn (Builder $query): Builder => $query->whereIn($translation['foreign'], $label_visible))
                    ->pluck($translation['foreign'])
                    ->all();

                $filtered_base->whereIn($key, $matching_keys);
            } else {
                $matching_keys = $label_relation['related']->newQuery()
                    ->where($label_relation['column'], 'like', '%' . $facet->search . '%')
                    ->when($label_visible !== null, fn (Builder $query): Builder => $query->whereIn($label_relation['ownerKey'], $label_visible))
                    ->pluck($label_relation['ownerKey'])
                    ->all();

                $filtered_base->whereIn($key, $matching_keys);
            }
        }

        $distinct_values = (int) (clone $filtered_base)->distinct()->count($key);

        $page_query = (clone $filtered_base)
            ->select($key)
            ->selectRaw('count(*) as aggregate')
            ->groupBy($key);

        $this->orderFacetPage($page_query, $model->getTable(), $key, $facet->sort, $label_relation);

        $rows = $page_query->forPage($facet->page, $facet->perPage)->get();

        $page_keys = $rows->pluck($key)->all();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row->{$key}] = (int) $row->aggregate;
        }

        $totals = $this->facetTotals($model, $permission_name, $key, $page_keys);
        $attributes = $this->resolveFacetLabels($model, $key, $page_keys, $facet->fields, $base->request);

        $values = array_map(static fn (mixed $value): array => [
            'key' => $value,
            'total' => $totals[$value] ?? 0,
            'count' => $counts[$value] ?? 0,
            'attributes' => $attributes[$value] ?? [],
        ], $page_keys);

        return new FacetPage(array_values($values), $distinct_values, $facet->page, $facet->perPage);
    }

    /**
     * The figures of an aggregate request under the permissions of the list (spec 4.2): the caller needs `select` on
     * the entity, names only relations and columns it may read, and every figure covers only the rows the
     * row-level ACL and the list filters leave.
     *
     * The engine reads the rows and the related entities through an {@see AggregateScope} of closures over the
     * helpers of the facets (ruling R5).
     *
     * @throws AuthorizationException when the caller may not select the entity, a relation the filters name, or the related entity of a relation group or of a group label
     * @throws AggregateException when the filters hold a relation node, which the list parser reads as a group of the main record; when a field or a filter property is not one the aggregate can read, the caller cannot read it, or it does not suit its function
     */
    public function aggregate(ListRequestData $base, AggregateQuery $query): AggregateResult
    {
        $model = $base->model;
        $request = $base->request;
        $filters = $base->filters;

        $permission_name = $this->auth->ensurePermission(
            $request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        if ($base->hasRelationFilterNode) {
            throw new AggregateException(
                AggregateErrorCode::InvalidField,
                'Relation filters are not supported on the aggregate route: filter on a dotted property such as "customer.country" instead.',
                'filters',
            );
        }

        if ($filters instanceof FiltersGroup) {
            $this->assertAggregateFilters($model, $filters);
        }

        // The fields of an aggregate are not list columns: they are checked below, against the aggregate rules.
        $this->authorizeRequestedRelations($base, include_columns: false);
        $this->assertAggregateFields($model, $query);
        $this->authorizeNamedRelations($base, array_values(array_filter([$query->group?->field, $query->group?->label])));

        $scope = new AggregateScope(
            model: $model,
            baseQuery: fn (): Builder => $this->listedRowsQuery($request, $model, $permission_name, $filters),
            filteredIds: fn (): BaseQueryBuilder => $this->relationParentIds($request, $model, $permission_name, $filters, null),
            visibleRelatedKeys: fn (Model $related, string $owner_key): ?BaseQueryBuilder => $this->visibleRelatedKeys($request, $model, $related, $owner_key),
            resolveToOne: fn (string $path): ?array => $this->resolveToOneColumn($model, $path),
            resolveLabels: fn (string $key, array $page_keys, string $label_field): array => array_map(
                static fn (array $attributes): mixed => $attributes[$label_field] ?? null,
                $this->resolveFacetLabels($model, $key, $page_keys, [$label_field], $request),
            ),
        );

        return $this->aggregateEngine()->run($scope, $query, CarbonImmutable::now());
    }

    /**
     * Page-scoped freshness fingerprint: filtered total + current page id/updated_at rows,
     * plus optional presence of client snapshot ids (on_page / off_page / gone).
     *
     * Reuses list auth, ACL injection, filters, sort and pagination. Selects only
     * primary key + updated_at (when the model has timestamps).
     *
     * Rows are read via the base query builder (no Eloquent hydration) so model
     * global `with()` scopes, `retrieved` hooks, and missing-attribute guards
     * cannot blow up when FK columns were intentionally omitted from the select.
     *
     * @return CrudResult data shape: `{ total, items, presence }`
     */
    public function freshness(ListRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        $this->authorizeRequestedRelations($requestData);
        $this->auth->injectAclFilters($requestData, $permission_name);

        $query = $model->newQuery();
        $this->query_builder->prepareAuthorizedQuery($query, $requestData, $this->relationAuthorizer());

        // Drop eager loads / wide selects from the list pipeline; fingerprint only.
        $query->withoutEagerLoads();
        $table = $model->getTable();
        $key_name = $model->getKeyName();
        $updated_at_column = $model->usesTimestamps() ? $model->getUpdatedAtColumn() : null;

        $select_columns = is_array($key_name)
            ? array_map(static fn (string $key): string => $table . '.' . $key, $key_name)
            : [$table . '.' . $key_name];

        if (is_string($updated_at_column) && $updated_at_column !== '') {
            $select_columns[] = $table . '.' . $updated_at_column;
        }

        $query->select($select_columns);

        $total_records = (clone $query)->count();

        // Page window on a clone so the filtered base query stays usable for presence.
        $page_query = clone $query;
        match (true) {
            $requestData->page !== null => $page_query
                ->skip($requestData->from - 1)
                ->take($requestData->to - $requestData->from + 1),
            $requestData->from !== null => tap($page_query, static function (Builder $q) use ($requestData): void {
                $q->skip($requestData->from - 1);

                if ($requestData->to !== null) {
                    $q->take($requestData->to - $requestData->from + 1);
                }
            }),
            isset($requestData->limit) => $page_query->take($requestData->take),
            default => $page_query,
        };

        $rows = $requestData->count
            ? collect()
            : $page_query->toBase()->get();

        $key_columns = is_array($key_name) ? $key_name : [$key_name];

        $items = $rows->map(
            fn (object $row): array => $this->mapFreshnessRow($row, $key_columns, $updated_at_column),
        )->values()->all();

        $presence = $this->buildFreshnessPresence(
            $query,
            $items,
            $key_name,
            $key_columns,
            $table,
            $updated_at_column,
            $this->normalizeFreshnessCheckIds($requestData),
        );

        return new CrudResult(
            data: [
                'total' => $total_records,
                'items' => $items,
                'presence' => $presence,
            ],
            meta: new CrudMeta(
                totalRecords: $total_records,
                currentRecords: count($items),
                currentPage: $requestData->page,
                totalPages: $requestData->page !== null ? $requestData->calculateTotalPages($total_records) : null,
                pagination: $requestData->pagination,
                from: $requestData->from,
                to: $requestData->to,
                class: $model::class,
                table: $model->getTable(),
                cachedAt: Date::now(),
            ),
        );
    }

    public function detail(DetailRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        // 1. Check permission
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // 2. Constrain by primary key first (from validated/input/route so record-not-found can 404)
        $query = $this->queryOfRequestedKey($model, $requestData->request, 'detail');

        // 3. Build query and apply ACL filters
        $this->authorizeRequestedRelations($requestData);
        $this->auth->applyAclFiltersToQuery($query, $permission_name);
        $this->query_builder->prepareAuthorizedQuery($query, $requestData, $this->relationAuthorizer());

        $data = $query->sole();

        $this->applyComputedMethods($data, $requestData);

        $meta = new CrudMeta(
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
            relations: $this->partialRelations($requestData->request, $data),
        );

        return new CrudResult(
            data: $data,
            meta: $meta,
        );
    }

    public function search(SearchRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        if ($model instanceof IExtendsModel) {
            return $this->searchExtender($requestData, $model);
        }

        $is_searchable_class = class_uses_trait($model, Searchable::class);

        if (! $is_searchable_class) {
            return new CrudResult(
                data: null,
                error: 'Full-search operation can be done only on Searchable entities',
                statusCode: Response::HTTP_BAD_REQUEST,
            );
        }

        // 2. Check permission
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // The relations and dotted columns load from the database and are checked in full; the filters and
        // sorts name index fields, so only the part of them that resolves to relations is checked.
        $this->authorizeRequestedRelations($requestData, lenient_filters: true);

        $readable = $this->readableExtenders($requestData);

        return match ($requestData->mode) {
            SearchMode::Orchestrated => $this->searchWithAdvanced($requestData, $permission_name, readable: $readable),
            SearchMode::Auto => ($this->advanced_search ?? app(AdvancedSearchService::class))->available($model)
                ? $this->searchWithAdvanced($requestData, $permission_name, readable: $readable)
                : $this->searchWithScout($requestData, $permission_name, readable: $readable),
            SearchMode::Basic => $this->searchWithScout($requestData, $permission_name, readable: $readable),
        };
    }

    /**
     * Reverts one record to a revision (D56, D62): `revert` on the entity and the record within its ACL, in the bin
     * included, since a revert leaves the bin alone (D61). A revert that needs approval answers 202 with the request.
     */
    public function revert(RevertRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        throw_unless($this->hasHistory($model), BadMethodCallException::class, sprintf("'%s' doesn't have history handling", $requestData->mainEntity));
        $this->assertCrudWriteAllowed($model, 'update');

        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            ActionEnum::Revert->value,
            $model->getConnectionName(),
        );

        $query = $this->queryOfRequestedKey($model, $requestData->request, 'revert');
        $traits = class_uses_recursive($model::class);

        if (in_array(CoreSoftDeletes::class, $traits, true)) {
            $query->withoutGlobalScope(CustomSoftDeletingScope::class);
        } elseif (in_array(EloquentSoftDeletes::class, $traits, true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        $this->auth->applyAclFiltersToQuery($query, $permission_name);
        $record = $query->sole();

        /** @var Model&HasVersions $record */
        $report = $record->revertToRevision($requestData->revision, $requestData->expectedRevision, $requestData->mode, $requestData->force);

        if ($report->pendingRequest instanceof Modification) {
            return $this->capturedResult([$report->pendingRequest]);
        }

        return new CrudResult(data: [
            'record' => $record->fresh() ?? $record,
            'revert' => [
                'target_revision' => $report->targetRevision,
                'revision' => $report->revision,
                'mode' => $report->mode->value,
                'partial' => $report->isPartial(),
                'restored_relations' => $report->restoredRelations,
                'skipped_columns' => $report->skippedColumns,
                'skipped_subjects' => $report->skippedSubjects,
            ],
        ]);
    }

    public function history(HistoryRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        throw_unless($this->hasHistory($model), BadMethodCallException::class, sprintf("'%s' doesn't have history handling", $requestData->mainEntity));

        // 1. Check permission
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        // The history shows who changed what and the past values: it needs `history` (or `revert`, which implies
        // it) besides `select` (D27). The answer is the same whether the record is hidden by its ACL or does not
        // exist, because it comes first.
        throw_unless(
            $this->relationAuthorizer()->mayReadHistory($requestData->request, $model),
            AuthorizationException::class,
            'User not allowed to access this resource',
        );

        // 2. Constrain by the key the request names, then apply ACL filters: without the key the query reads every
        // row of the table, and `sole()` fails on several of them or answers the one row the ACL leaves visible.
        $query = $this->queryOfRequestedKey($model, $requestData->request, 'history');
        $this->authorizeRequestedRelations($requestData);
        $this->auth->applyAclFiltersToQuery($query, $permission_name);
        $this->query_builder->prepareAuthorizedQuery($query, $requestData, $this->relationAuthorizer());

        $query->with('history', function (Relation $q) use ($requestData): void {
            // A version loads on its own the record it belongs to, which is the `record` of this answer and would
            // load its own default relations unchecked: it is left out. The other relations a version loads on its
            // own obey the rule.
            $q->getQuery()->without('versionable');
            $this->query_builder->guardEngineQuery($q->getQuery(), $this->relationAuthorizer(), $requestData->request);
            $q->latest();

            $q->take($requestData->limit ?? CrudReadCaps::history());
        });

        // The proposed values waiting for approval are for who may change or approve the record, not for every reader
        // of its history.
        if (! preview() && $this->useHasApproval($model) && $this->relationAuthorizer()->maySeePendingChanges($requestData->request, $model)) {
            $query->with('modifications');
        }

        $data = $query->sole();

        $this->applyComputedMethods($data, $requestData);

        $history_relation = $data->getRelation('history');
        $history_array = [];

        if ($history_relation !== null && $history_relation instanceof Collection) {
            // Who made the change and who was really behind it: the caller already holds `history` (above), and the
            // other readers of a version never see either column.
            $history_array = $history_relation
                ->each(static fn (Version $version): Version => $version->makeVisible([config('versionable.user_foreign_key', 'user_id'), 'impersonator_id']))
                ->toArray();
        }

        $meta = new CrudMeta(
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
        );

        // The model serializes its own record, so the attributes it hides from the anonymous user and the media
        // projection of the api guard apply; the history and the modifications are given beside it.
        $record_array = (clone $data)->unsetRelation('history')->unsetRelation('modifications')->toArray();

        $payload = [
            'record' => $record_array,
            'history' => $history_array,
            // Where a compaction cut the history: the versions before it are one compacted entry (D46, D64).
            'compacted_before' => $this->hasHistory($data) ? resolve(AggregateAnchors::class)->compactedBefore($data) : null,
        ];

        return new CrudResult(
            data: $payload,
            meta: $meta,
        );
    }

    public function tree(TreeRequestData $requestData): CrudResult
    {
        $model = $requestData->model;

        throw_unless($this->useRecursiveRelationships($model), UnexpectedValueException::class, sprintf("'%s' is not a hierarchical class", $requestData->mainEntity));

        // 1. Check permission
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        $tree_relation_type = [];

        if ($requestData->parents && $requestData->children) {
            $tree_relation_type = 'bloodline';
        } elseif ($requestData->parents) {
            $tree_relation_type = 'ancestorsAndSelf';
        } elseif ($requestData->children) {
            $tree_relation_type = 'descendantsAndSelf';
        }

        // 2. Build query and apply ACL filters. The tree relation is the engine's own, added after the
        //    request relations so that it is not taken for a relation the model loads on its own.
        $this->authorizeRequestedRelations($requestData);
        $query = $model->newQuery();
        $this->auth->applyAclFiltersToQuery($query, $permission_name);
        $this->query_builder->prepareAuthorizedQuery($query, $requestData, $this->relationAuthorizer());

        if (is_string($tree_relation_type)) {
            // The nodes are records of the same entity: the root's ACL leaves out the ones it hides. The tree
            // relation joins the closure table, whose columns share no name with the model table, so the visible
            // keys are matched on the qualified key of the related model.
            $visible = $this->visibleRelatedKeys($requestData->request, $model, $model->newInstance(), $model->getKeyName());

            $query->with([$tree_relation_type => function (Relation $nodes) use ($visible, $requestData): void {
                // Added after the request relations, so the guard has not seen this query: the relations the nodes
                // load on their own, and the ones their appended attributes read (a cover), follow the rule here,
                // once for all the nodes.
                $this->query_builder->guardEngineQuery($nodes->getQuery(), $this->relationAuthorizer(), $requestData->request);

                if ($visible !== null) {
                    $nodes->getQuery()->whereIn($nodes->getRelated()->getQualifiedKeyName(), $visible);
                }
            }]);
        }

        // As in list(): the table-level select permission was ensured above and the ACL filters narrow both the roots
        // and the nodes of the walk, which are records of the same class. Any one registered permission allows the
        // per-row check, the record's own among them, so it would pass for every row: it is suppressed for this
        // class while hydrating. Relations of other classes stay guarded.
        // A keyed read answers one subtree and is not capped. Without a key the roots are bounded: ordered by key so
        // the cut is stable, one more than the cap is read to tell that the answer was truncated.
        $has_key = $requestData->request->has(is_array($requestData->primaryKey) ? $requestData->primaryKey[0] : $requestData->primaryKey);
        $root_cap = CrudReadCaps::pageSize();

        $data = RetrievedSelectGuard::without(
            $model::class,
            fn (): Model|Collection => $has_key
                ? $query->sole()
                : $query->orderBy($model->getQualifiedKeyName())->limit($root_cap + 1)->get(),
        );

        $truncated = null;

        if (! $has_key && $data instanceof Collection) {
            $truncated = $root_cap < $data->count();

            if ($truncated) {
                $data = $data->take($root_cap);
            }
        }

        $this->applyComputedMethods($data, $requestData);

        $meta = new CrudMeta(
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
            truncated: $truncated,
        );

        return new CrudResult(
            data: $data,
            meta: $meta,
        );
    }

    /**
     * The permission checks a read runs before it queries, for a response served from the cache: the select
     * permission on the entity, the right to read the history for a history read, and the permission on every
     * relation the request names. A lost permission refuses a cached response even when no invalidation reached it.
     *
     * @throws AuthorizationException when the caller may no longer read what the request asks for
     * @throws InvalidArgumentException when a name of the request is not a relation
     */
    public function authorizeCachedRead(CrudRequestData $requestData): void
    {
        $model = $requestData->model;

        $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        if ($requestData instanceof HistoryRequestData) {
            throw_unless(
                $this->relationAuthorizer()->mayReadHistory($requestData->request, $model),
                AuthorizationException::class,
                'User not allowed to access this resource',
            );
        }

        if ($requestData instanceof SelectRequestData) {
            $this->authorizeRequestedRelations($requestData);
        }
    }

    public function insert(ModifyRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, 'insert');
        $this->auth->ensurePermission($requestData->request, $model->getTable(), 'insert', $model->getConnectionName());
        $changes = $requestData->changes;
        $translations = $this->takeTranslations($model, $changes);
        $discarded_values = $this->removeNonFillableProperties($model, $changes);
        $this->assertPublishAllowed($requestData->request, $model, $changes);
        $relations = $this->resolveSyncableRelations($model, $requestData->relations, $requestData->request);

        if ($translations === [] || ! $model instanceof ITranslatableModel) {
            $created = $model->create($changes);
        } else {
            $created = $model->newInstance($changes);
            $created->fillTranslations($translations);
            $created->save();
        }

        throw_unless($created, LogicException::class, 'Record not created');

        // A creation that waits for approval has no record to attach to.
        if ($relations !== [] && $created->exists) {
            $sync = fn () => $this->syncModelRelations($requestData->request, $created, $relations);

            if (method_exists($created, 'withinRevision')) {
                $created->withinRevision($sync);
            } else {
                $sync();
            }
        }

        $captured = $this->pendingRequestOf($created);

        if ($captured instanceof Modification) {
            return $this->capturedResult([$captured]);
        }

        $error = $discarded_values === [] ? null : implode(', ', $discarded_values);

        return new CrudResult(
            data: $created,
            error: $error,
            statusCode: Response::HTTP_CREATED,
        );
    }

    public function update(ModifyRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, 'update');
        $permission_name = $this->auth->ensurePermission($requestData->request, $model->getTable(), 'update', $model->getConnectionName());

        $key_value = $this->requiredModelKeyValue($requestData);
        $found_records = $this->aclFiltered(
            $model->newQuery()->where($this->keyValueToWhereCondition($model, $key_value)),
            $permission_name,
        )->lazy(100);
        $changes = $requestData->changes;
        $translations = $this->takeTranslations($model, $changes);
        $discarded_values = $this->removeNonFillableProperties($model, $changes);
        $relations = $this->resolveSyncableRelations($model, $requestData->relations, $requestData->request);
        $expected_relations = array_intersect_key($requestData->expectedRelations, $relations);

        $updated_records = new Collection();
        $captured = [];
        $found_count = 0;
        $lock_version = $this->requestedLockVersion($requestData);
        $request = $requestData->request;

        $model->getConnection()->transaction(function () use ($found_records, $updated_records, $changes, $translations, $relations, $expected_relations, $lock_version, $request, &$found_count, &$captured): void {
            foreach ($found_records as $found_record) {
                $found_count++;

                if ($lock_version !== null && method_exists($found_record, 'currentLockVersion')) {
                    // Optimistic locking: the version the client read. Setting it here makes the
                    // update fail loudly if somebody else has written the row in the meantime.
                    $found_record->setAttribute($found_record::lockVersionColumn(), $lock_version);
                }

                // The record and its relations are one revision of it (D42).
                $write = function () use ($found_record, $changes, $translations, $relations, $expected_relations, $request, &$captured): bool {
                    // Compared before any write, the record locked by its revision scope (D40).
                    $this->assertExpectedMembership($request, $found_record, $expected_relations);

                    $targets = [];

                    if ($relations !== []) {
                        $this->assertRelationSyncAllowed($found_record);
                        $targets = $this->relationSyncTargets($request, $found_record, $relations);

                        // A pivot dirties no column: staged, the membership joins what the save is captured on.
                        if (method_exists($found_record, 'stageRelationSync')) {
                            $found_record->stageRelationSync($targets);
                        }
                    }

                    $this->assertPublishAllowed($request, $found_record, $changes);

                    if ($translations !== [] && $found_record instanceof ITranslatableModel) {
                        $found_record->fillTranslations($translations);
                    }

                    /** @psalm-suppress InvalidArgument */
                    $mutated = (bool) $found_record->update($changes);
                    $pending = $mutated ? null : $this->pendingRequestOf($found_record);

                    if (method_exists($found_record, 'clearStagedRelationSync')) {
                        $found_record->clearStagedRelationSync();
                    }

                    if ($pending instanceof Modification) {
                        $captured[] = $pending;
                    }

                    // A captured write carries the membership in its modification; applying it is the approver's.
                    if ($relations !== [] && ! $pending instanceof Modification) {
                        $this->syncRelationTargets($found_record, $targets);
                        $mutated = true;
                    }

                    return $mutated;
                };
                $mutated = (bool) (method_exists($found_record, 'withinRevision') ? $found_record->withinRevision($write) : $write());

                if ($mutated) {
                    $fresh = $found_record->fresh();

                    if ($fresh instanceof Model) {
                        $updated_records->add($fresh);
                    }
                }
            }
        });
        throw_if($found_count === 0 && $requestData->request->has('id'), ModelNotFoundException::class, 'No model Found');

        $error = $this->filterExpectedDiscardedForError($discarded_values, $requestData);

        if ($captured !== []) {
            return $this->capturedResult($captured, $found_count === 1 ? null : $updated_records, $error);
        }

        return new CrudResult(
            data: $updated_records,
            error: $error,
        );
    }

    public function delete(ModifyRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, 'delete');
        $permission_name = $this->auth->ensurePermission($requestData->request, $model->getTable(), 'forceDelete', $model->getConnectionName());
        $key_value = $this->requiredModelKeyValue($requestData);
        $found_records = $this->aclFiltered(
            $model->newQuery()->where($this->keyValueToWhereCondition($model, $key_value)),
            $permission_name,
        )->lazy(100);

        $found_count = 0;
        $deleted_count = 0;
        $captured = [];
        $model->getConnection()->transaction(function () use ($found_records, &$found_count, &$deleted_count, &$captured): void {
            foreach ($found_records as $found_record) {
                $found_count++;

                if ($found_record->forceDelete()) {
                    $deleted_count++;
                } elseif (($pending = $this->pendingRequestOf($found_record)) instanceof Modification) {
                    $captured[] = $pending;
                }
            }
        });
        throw_if($found_count === 0 && $requestData->request->has('id'), ModelNotFoundException::class, 'No model Found');

        if ($captured !== []) {
            return $this->capturedResult($captured, $found_count === 1 ? null : ['deleted' => $deleted_count]);
        }

        return new CrudResult(
            data: ['deleted' => $deleted_count],
            statusCode: Response::HTTP_OK,
        );
    }

    public function doActivateOperation(ModifyRequestData $requestData, string $operation): CrudResult
    {
        $model = $requestData->model;
        $is_activate = $operation === 'activate';

        // activate restores a soft-deleted record (restore permission); inactivate
        // soft-deletes a live one (delete permission). The permission must match the
        // operation on both gates — previously the entity gate distinguished them but
        // the user gate always required 'restore', so soft-deleting demanded the
        // restore permission.
        $required_permission = $is_activate ? 'restore' : 'delete';
        $this->assertCrudWriteAllowed($model, $required_permission);
        $permission_name = $this->auth->ensurePermission($requestData->request, $model->getTable(), $required_permission, $model->getConnectionName());
        $key_value = $this->requiredModelKeyValue($requestData);
        $found_record = $this->aclFiltered(
            $this->newQueryWithTrashed($model)->where($this->keyValueToWhereCondition($model, $key_value)),
            $permission_name,
        )->firstOrFail();

        if ($is_activate) {
            throw_unless(method_exists($found_record, 'restore'), LogicException::class, 'Record not activated');

            if (! $found_record->restore()) {
                $captured = $this->pendingRequestOf($found_record);
                throw_unless($captured instanceof Modification, LogicException::class, 'Record not activated');

                return $this->capturedResult([$captured]);
            }

            return new CrudResult(
                data: $found_record,
            );
        }

        if (! $found_record->delete()) {
            $captured = $this->pendingRequestOf($found_record);
            throw_unless($captured instanceof Modification, LogicException::class, 'Record not inactivated');

            return $this->capturedResult([$captured]);
        }

        return new CrudResult(
            data: $found_record,
        );
    }

    /**
     * A write over many records (spec 2026-12-17-crud-write-routes-take-many-records-design.md). Each record is its
     * own unit: it runs through the single-record write of the verb, in its own transaction, with that write's
     * validation, permission, row ACL, lock and approval capture, and gets its own outcome. A refusal or a failure
     * of one record never stops the others; there is no all-or-nothing mode.
     *
     * The table permission and the model's own refusal are checked once, before any record: a caller who may not do
     * the verb at all gets the single write's answer for the whole request. A lock asks its permission by the shape
     * of the lock, so that one is asked of each record.
     */
    public function many(ManyRecordsData $requestData): CrudResult
    {
        $model = $requestData->model;
        [$guarded_operation, $permission] = match ($requestData->verb) {
            'insert' => ['insert', 'insert'],
            'update' => ['update', 'update'],
            'activate' => ['restore', 'restore'],
            'inactivate' => ['delete', 'delete'],
            'delete' => ['delete', 'forceDelete'],
            default => [$requestData->verb, null],
        };
        $this->assertCrudWriteAllowed($model, $guarded_operation);

        if ($permission !== null) {
            $this->auth->ensurePermission($requestData->request, $model->getTable(), $permission, $model->getConnectionName());
        }

        $this->assertSharedPatchValid($requestData);

        $outcomes = [];

        foreach (array_keys($requestData->records) as $index) {
            $outcomes[] = $this->manyOutcomeOf($requestData, $index)->toArray();
        }

        return new CrudResult(data: $outcomes, statusCode: Response::HTTP_OK);
    }

    public function activate(ModifyRequestData $requestData): CrudResult
    {
        return $this->doActivateOperation($requestData, 'activate');
    }

    public function inactivate(ModifyRequestData $requestData): CrudResult
    {
        return $this->doActivateOperation($requestData, 'inactivate');
    }

    public function approve(ModifyRequestData $requestData): CrudResult
    {
        return $this->doApproveOperation($requestData, 'approve');
    }

    public function disapprove(ModifyRequestData $requestData): CrudResult
    {
        return $this->doApproveOperation($requestData, 'disapprove');
    }

    /**
     * Withdraw a request the caller authored, before its decision. The record needs only to be
     * readable: the request is the author's own, and the vote service refuses anybody else.
     */
    public function withdraw(ModifyRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, 'withdraw');
        $this->auth->ensurePermission($requestData->request, $model->getTable(), 'select', $model->getConnectionName());

        $modification_key = $requestData->changes['modification'] ?? null;
        throw_unless(is_int($modification_key) || is_string($modification_key), InvalidArgumentException::class, 'The modification to withdraw is required.');

        $user = Auth::user();
        throw_unless($user instanceof User, LogicException::class, 'Authenticated user is required.');

        $modification = (new Modification())->setConnection($model->getConnectionName())->newQuery()
            ->where('modifiable_type', $model::class)
            ->whereKey($modification_key)
            ->firstOrFail();

        resolve(ModificationVoteService::class)->withdraw($user, $modification);

        return new CrudResult(
            data: ['withdrawn' => $modification->getKey()],
        );
    }

    public function lock(ModifyRequestData $requestData): CrudResult
    {
        return $this->doLockOperation($requestData, 'lock');
    }

    public function unlock(ModifyRequestData $requestData): CrudResult
    {
        return $this->doLockOperation($requestData, 'unlock');
    }

    public function clearModelCache(CrudRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $table = $model->getTable();
        $cache = Cache::store();

        if ($cache instanceof CacheRepository) {
            $cache->clearByEntity($model);
        }

        return new CrudResult(
            data: $table . ' cached cleared',
            statusCode: Response::HTTP_OK,
        );
    }

    /**
     * Active modifications for an entity type (publisher approval inbox).
     *
     * @return CrudResult{data: list<array<string, mixed>>}
     */
    public function pendingApprovals(CrudRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'approve',
            $model->getConnectionName(),
        );

        $connection = $model->getConnectionName();
        $modification_prototype = (new Modification())->setConnection($connection);

        $query = $this->decidableModifications($modification_prototype->newQuery()->activeOnly(), $model)
            ->with(['modifiable', 'modifier'])
            ->oldest();

        $modifications = $this->aclFilteredIfDefined($query, PermissionName::forModel(new Modification(), 'select'))->get();

        $rows = $modifications->map(self::pendingApprovalRow(...))->values();

        return new CrudResult(
            data: $rows,
            meta: new CrudMeta(
                totalRecords: $rows->count(),
                currentRecords: $rows->count(),
                class: $model::class,
                table: $model->getTable(),
                cachedAt: Date::now(),
            ),
        );
    }

    /**
     * Soft-kept disapproval for the authenticated modifier on one record (editor rejection banner).
     */
    /**
     * Every pending request the user can vote on, on any entity, plus their own. Voting follows
     * the table's `approve` or `disapprove` permission; the author never votes on their request.
     */
    public function allPendingApprovals(User $user): CrudResult
    {
        $votable_types = Modification::query()
            ->activeOnly()
            ->distinct()
            ->pluck('modifiable_type')
            ->filter(static fn (mixed $type): bool => is_string($type) && class_exists($type) && is_subclass_of($type, Model::class)
                && ($user->can(PermissionName::forModel(new $type(), 'approve'))))
            ->values()
            ->all();

        $query = Modification::query()
            ->activeOnly()
            ->where(function (Builder $visible) use ($votable_types, $user): void {
                foreach ($votable_types as $type) {
                    $visible->orWhere(fn (Builder $votable): Builder => $this->decidableModifications($votable, new $type()));
                }

                $visible->orWhere(static fn (Builder $mine): Builder => $mine->where('modifier_type', $user::class)->where('modifier_id', $user->getKey()));
            })
            ->with(['modifiable', 'modifier'])
            ->oldest();

        $modifications = $this->aclFilteredIfDefined($query, PermissionName::forModel(new Modification(), 'select'))->get();

        $rows = $modifications->map(static function (Modification $modification) use ($user): Fluent {
            $row = self::pendingApprovalRow($modification);
            $type = $modification->modifiable_type;
            $is_mine = $modification->modifier_type === $user::class && $modification->modifier_id === ModelKey::of($user);

            $row['modifiable_type'] = $type;
            $row['entity'] = is_string($type) && is_a($type, Model::class, true) ? (new $type())->getTable() : null;
            $row['operation'] = $modification->operation->value;
            $row['is_mine'] = $is_mine;
            // Somebody else's request is listed only when the user may decide on it.
            $row['can_vote'] = ! $is_mine;

            return $row;
        })->values();

        return new CrudResult(
            data: $rows,
            meta: new CrudMeta(
                totalRecords: $rows->count(),
                currentRecords: $rows->count(),
                cachedAt: Date::now(),
            ),
        );
    }

    public function latestDisapproval(CrudRequestData $requestData): CrudResult
    {
        $model = $requestData->model;
        $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'select',
            $model->getConnectionName(),
        );

        $user = Auth::user();
        throw_unless($user instanceof User, LogicException::class, 'Authenticated user is required.');

        $record_id = $requestData->request->input('id');
        $found_record = $model->newQuery()->whereKey($record_id)->firstOrFail();

        $connection = $found_record->getConnectionName();
        $modification_prototype = (new Modification())->setConnection($connection);

        $modifier_types = array_values(array_unique([
            $user::class,
            User::class,
            \App\Models\User::class,
        ]));

        /** @var Modification|null $modification */
        $modification = $modification_prototype->newQuery()
            ->where('modifiable_type', $model::class)
            ->where('modifiable_id', $found_record->getKey())
            ->where('modifier_id', $user->getKey())
            ->whereIn('modifier_type', $modifier_types)
            ->inactiveOnly()
            ->whereHas('disapprovals')
            ->with(['disapprovals' => static fn (Relation $query) => $query->latest('id')])
            ->latest('id')
            ->first();

        if ($modification === null) {
            return new CrudResult(
                data: null,
                meta: new CrudMeta(
                    totalRecords: 0,
                    currentRecords: 0,
                    class: $model::class,
                    table: $model->getTable(),
                    cachedAt: Date::now(),
                ),
            );
        }

        /** @var Disapproval|null $disapproval */
        $disapproval = $modification->disapprovals->first();

        return new CrudResult(
            data: new Fluent([
                'id' => $modification->modifiable_id,
                'modification_id' => $modification->getKey(),
                'reason' => $disapproval?->reason,
                'modifications' => $modification->modifications,
                'disapproved_at' => $disapproval?->getAttribute('created_at'),
                'disapprover_id' => $disapproval?->disapprover_id,
                'disapprover_type' => $disapproval?->disapprover_type,
            ]),
            meta: new CrudMeta(
                totalRecords: 1,
                currentRecords: 1,
                class: $model::class,
                table: $model->getTable(),
                cachedAt: Date::now(),
            ),
        );
    }

    /**
     * One pending request as the inbox lists it: the record, its label and the quorum still missing.
     *
     * @return Fluent<string, mixed>
     */
    private static function pendingApprovalRow(Modification $modification): Fluent
    {
        $modifiable = $modification->modifiable;
        $label = null;

        if ($modifiable instanceof Model) {
            $attributes = $modifiable->getAttributes();
            $label = $attributes['title'] ?? $attributes['name'] ?? null;
        }

        return new Fluent([
            'id' => $modification->modifiable_id,
            'modification_id' => $modification->getKey(),
            'title' => $label,
            'created_at' => $modification->getAttribute('created_at'),
            'approvers_required' => $modification->approvers_required,
            'approvers_remaining' => $modification->approversRemaining,
            'modifier_id' => $modification->modifier_id,
            'modifier_type' => $modification->modifier_type,
        ]);
    }

    /**
     * The properties the filters of a request name, through their nested groups. A scope filter names none, and a
     * relation filter comes only from an ACL.
     *
     * @return list<string>
     */
    private static function filterProperties(FiltersGroup $filters): array
    {
        $properties = [];

        foreach ($filters->filters as $filter) {
            if ($filter instanceof FiltersGroup) {
                array_push($properties, ...self::filterProperties($filter));
            } elseif ($filter instanceof Filter) {
                $properties[] = $filter->property;
            }
        }

        return $properties;
    }

    /**
     * Runs the read with the per-row select check of every given class suppressed.
     *
     * @param  list<class-string>  $classes
     * @param  Closure(): Collection<int, Model>  $read
     * @return Collection<int, Model>
     */
    private static function withoutSelectGuards(array $classes, Closure $read): Collection
    {
        if ($classes === []) {
            return $read();
        }

        $class = array_shift($classes);

        return RetrievedSelectGuard::without($class, static fn (): Collection => self::withoutSelectGuards($classes, $read));
    }

    /**
     * Select a facet group's key and the distinct count of the counted column under the aliases the page reads.
     * Both columns go through the grammar, as the builder would quote them: a key that is a reserved word
     * (`id`, `type` on Db2) is otherwise left bare in the raw select.
     */
    private static function selectFacetCounts(BaseQueryBuilder $query, string $key, string $counted): BaseQueryBuilder
    {
        $grammar = $query->getGrammar();

        return $query
            ->selectRaw($grammar->wrap($key) . ' as facet_key')
            ->selectRaw('count(distinct ' . $grammar->wrap($counted) . ') as aggregate');
    }

    /**
     * Sets `_abilities` on each row of the page: the flags of the requested operations only.
     *
     * @param  Collection<int|string, mixed>  $rows
     * @param  list<'update'|'delete'>  $operations
     */
    private function attachRowAbilities(Collection $rows, ListRequestData $requestData, array $operations): void
    {
        $models = $rows->filter(static fn (mixed $row): bool => $row instanceof Model);
        $keys = $models->map(static fn (Model $row): int|string => $row->getKey())->values()->all();
        $answer = new RowAbilities($this->auth)->for($requestData->model, $requestData->request, $operations, $keys);

        foreach ($models as $row) {
            $row->setAttribute('_abilities', $answer[$row->getKey()] ?? []);
        }
    }

    /**
     * Narrow a modifications query to the requests on $model's table the user may decide on: the
     * table's `approve` ACL restricts which records, and a pending create, which has no record yet
     * for the ACL to read, stays in. A trashed record awaiting a restore, or one hidden while its
     * deletion waits, is still a record to decide on.
     *
     * @param  Builder<Modification>  $query
     * @return Builder<Modification>
     */
    private function decidableModifications(Builder $query, Model $model): Builder
    {
        $query->where('modifiable_type', $model::class);

        $permission = PermissionName::forModel($model, 'approve');

        if (! $this->permissionExists($permission) || ! $this->auth->getAclFilters($permission) instanceof FiltersGroup) {
            return $query;
        }

        $records = $this->aclFiltered(
            $this->newQueryWithTrashed($model)->withoutGlobalScope(PendingDeletionStrategy::HIDE_SCOPE)->select($model->getQualifiedKeyName()),
            $permission,
        );

        return $query->where(static fn (Builder $decidable): Builder => $decidable->whereNull('modifiable_id')->orWhereIn('modifiable_id', $records));
    }

    /**
     * Count occurrences of each value of a facet field within an ACL-scoped query.
     *
     * A real base-table column is counted with a single portable `GROUP BY`
     * aggregate on the underlying query (nothing hydrated into PHP). A computed
     * accessor has no column to group on, so it falls back to hydrating the models
     * and counting the resolved attribute values in memory, with the relations the
     * model loads on its own under the caller's permissions, as in a list. Both
     * paths return a value-keyed map of integer counts.
     *
     * @return \Illuminate\Support\Collection<array-key, int>
     */
    private function columnValueCounts(Builder $query, string $field, bool $is_real_column, Request $request): \Illuminate\Support\Collection
    {
        if (! $is_real_column) {
            $max_rows = CrudReadCaps::facetRows();

            if ($max_rows < $query->count()) {
                throw ValidationException::withMessages(['columns' => sprintf('facet too large: "%s" is computed over more than %d rows', $field, $max_rows)]);
            }

            $this->query_builder->guardEngineQuery($query, $this->relationAuthorizer(), $request);

            return $query->get()->pluck($field)->countBy();
        }

        return $query
            ->toBase()
            ->reorder()
            ->select($field)
            ->selectRaw('count(*) as aggregate')
            ->groupBy($field)
            ->pluck('aggregate', $field)
            ->map(static fn (mixed $count): int => (int) $count);
    }

    /**
     * Refuses a request that names a relation whose entity the caller may not select (spec 8.1, R6), and one
     * that names something that is not a relation, before any of those names is called.
     *
     * @throws AuthorizationException when the caller may not select an entity the request names
     * @throws InvalidArgumentException when a name of the request is not a relation
     */
    private function authorizeRequestedRelations(SelectRequestData $request_data, bool $lenient_filters = false, bool $include_columns = true): void
    {
        $this->assertComputedColumns($request_data);
        $this->assertReadableColumns($request_data, $include_columns);

        $this->relationAuthorizer()->authorizePaths(
            $request_data->request,
            $request_data->model,
            $this->query_builder->requestedRelationPaths($request_data->model, $request_data, $lenient_filters, $include_columns),
        );
    }

    /**
     * {@see authorizeRequestedRelations()} for names a request holds outside the parameters of a list: the fields of
     * its facets and of its aggregate.
     *
     * @param  list<string>  $names
     *
     * @throws AuthorizationException when the caller may not select an entity one of the names leads to
     */
    private function authorizeNamedRelations(SelectRequestData $request_data, array $names): void
    {
        $this->relationAuthorizer()->authorizePaths(
            $request_data->request,
            $request_data->model,
            $this->query_builder->namedRelationPaths($request_data->model, $names),
        );
    }

    /**
     * Every name of an open facet, from the main model: the fields and the label of a relation facet are names of the
     * related entity.
     *
     * @return list<string>
     */
    private function facetNames(FacetQuery $facet): array
    {
        $labels = [...$facet->fields, ...($facet->labelField === null ? [] : [$facet->labelField])];

        if ($facet->relation === null) {
            return [$facet->groupBy, ...$labels];
        }

        return [$facet->relation, ...array_map(static fn (string $label): string => $facet->relation . '.' . $label, $labels)];
    }

    /**
     * A facet counts and labels values: a related record is not one, and reading it from each row would load it row by
     * row, outside its ACL. A display field of a facet must be a readable attribute.
     *
     * @throws InvalidArgumentException when the name is a relation of the model or not a readable attribute
     */
    private function assertFacetValue(Model $model, string $field): void
    {
        throw_if(
            $this->query_builder->namedRelationPaths($model, [$field]) !== [],
            InvalidArgumentException::class,
            sprintf("Facet field '%s' is a relation of %s, not a value: name one of its columns.", $field, $model::class),
        );

        if (! SchemaInspector::getInstance()->hasColumn($field, $model->getTable(), $model->getConnectionName())) {
            ComputedColumnGuard::assertReadableAttribute($model, $field);
        }
    }

    /**
     * Reads the display fields of a facet. One that is not a column is read only where the query and the row can give
     * it; where they cannot, the request is refused by its name.
     *
     * @param  list<string>  $fields
     * @param  Closure(): void  $read
     *
     * @throws InvalidArgumentException when a field is not a readable attribute
     */
    private function readDisplayFields(Model $model, array $fields, Closure $read): void
    {
        foreach ($fields as $field) {
            $this->assertFacetValue($model, $field);
        }

        try {
            $read();
        } catch (QueryException|MissingAttributeException $exception) {
            $this->assertFacetColumns($model, $fields, $exception);

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $fields
     *
     * @throws InvalidArgumentException when a field is not a column of the model
     */
    private function assertFacetColumns(Model $model, array $fields, ?Throwable $previous = null): void
    {
        foreach ($fields as $field) {
            if (! SchemaInspector::getInstance()->hasColumn($field, $model->getTable(), $model->getConnectionName())) {
                throw new InvalidArgumentException(sprintf("Facet field '%s' is not a readable attribute of %s.", $field, $model::class), previous: $previous);
            }
        }
    }

    /**
     * Refuses, before anything is queried, a request that would read through the query a column the caller does
     * not receive in the serialization (a column hidden from the anonymous user, a media column outside the
     * projection): the sorts, the filter properties, the group_by keys and the aggregated columns. The filters
     * are the caller's own: the ACL filters, which name columns on their own authority, are merged afterwards.
     *
     * @throws InvalidArgumentException when a name of the request is not readable by the caller
     */
    private function assertReadableColumns(SelectRequestData $request_data, bool $include_columns): void
    {
        $model = $request_data->model;

        if ($include_columns) {
            foreach ($request_data->columns as $column) {
                if ($column->type->isAggregateColumn() && ! Str::endsWith($column->name, '.*')) {
                    ReadableColumnGuard::assertReadablePath($model, $column->name);
                }
            }
        }

        if (! $request_data instanceof ListRequestData) {
            return;
        }

        foreach ($request_data->sort ?? [] as $sort) {
            ReadableColumnGuard::assertReadablePath($model, (string) $sort->property);
        }

        foreach ($request_data->group_by as $group) {
            ReadableColumnGuard::assertReadablePath($model, $group);
        }

        if ($request_data->filters instanceof FiltersGroup) {
            $this->assertReadableFilters($model, $request_data->filters);
        }
    }

    /**
     * @throws InvalidArgumentException when a filter property is not readable by the caller
     */
    private function assertReadableFilters(Model $model, FiltersGroup $filters): void
    {
        foreach (self::filterProperties($filters) as $property) {
            ReadableColumnGuard::assertReadablePath($model, $property);
        }

        $this->assertReadableRelationFilters($model, $filters);
    }

    /**
     * The conditions of a relation node of the request are columns of the related entity, and obey the readable-column
     * rule there.
     *
     * @throws InvalidArgumentException when a condition names a column the caller does not receive
     */
    private function assertReadableRelationFilters(Model $model, FiltersGroup $filters): void
    {
        foreach ($filters->filters as $node) {
            if ($node instanceof FiltersGroup) {
                $this->assertReadableRelationFilters($model, $node);

                continue;
            }

            if (! $node instanceof RelationFilter || ! $node->from_client) {
                continue;
            }

            $related = RelationGuard::relationOf($model, $node->relation)?->getRelated();

            if (! $related instanceof Model) {
                continue;
            }

            foreach (self::filterProperties($node->filters) as $property) {
                ReadableColumnGuard::assertReadablePath($related, $property);
            }
        }
    }

    /**
     * The facet fields of a request obey the readable-column rule of its sorts and filters: a facet counts the
     * values of its field, which is reading them.
     *
     * @throws InvalidArgumentException when a facet field is not readable by the caller
     */
    private function assertReadableFacet(Model $model, FacetQuery $facet): void
    {
        if ($facet->relation === null) {
            ReadableColumnGuard::assertReadablePath($model, $facet->groupBy);

            foreach ($facet->fields as $field) {
                ReadableColumnGuard::assertReadablePath($model, $field);
            }

            if ($facet->labelField !== null) {
                ReadableColumnGuard::assertReadablePath($model, $facet->labelField);
            }

            return;
        }

        ReadableColumnGuard::assertReadablePath($model, $facet->relation);
        $related = $this->resolveManyRelation($model, $facet->relation)?->getRelated();

        if (! $related instanceof Model) {
            return;
        }

        foreach ([...$facet->fields, ...($facet->labelField === null ? [] : [$facet->labelField])] as $field) {
            ReadableColumnGuard::assertReadablePath($related, $field);
        }
    }

    /**
     * Refuses, before anything is queried or called, a request that would make a model run code it did not
     * declare for the CRUD read: a `method` column the model does not declare as computable, an appended
     * attribute without an accessor, a group_by key naming a method.
     *
     * @throws InvalidArgumentException when a name of the request is not computable or not readable
     */
    private function assertComputedColumns(SelectRequestData $request_data): void
    {
        $model = $request_data->model;
        $table = $model->getTable();

        foreach ($request_data->columns as $column) {
            if ($column->type !== ColumnType::Method && $column->type !== ColumnType::Append) {
                continue;
            }

            $segments = explode('.', str_replace($table . '.', '', $column->name));
            $name = (string) array_pop($segments);
            $target = ComputedColumnGuard::modelAt($model, $segments);

            if ($column->type === ColumnType::Method) {
                ComputedColumnGuard::assertMethod($target, $name);
            } else {
                ComputedColumnGuard::assertAppend($target, $name);
            }
        }

        if ($request_data instanceof ListRequestData) {
            foreach ($request_data->group_by as $group) {
                // The grouping reads the relation from each row: one the CRUD never loads cannot be grouped on.
                throw_if(
                    (Str::contains($group, '.') && QueryBuilder::isBlackListedPath(Str::beforeLast($group, '.')))
                        || array_any($this->query_builder->namedRelationPaths($model, [$group]), QueryBuilder::isBlackListedPath(...)),
                    InvalidArgumentException::class,
                    sprintf('"%s" cannot be grouped on: the CRUD does not load that relation.', $group),
                );

                ComputedColumnGuard::assertReadablePath($model, $group);
            }
        }
    }

    /**
     * The relations of a detail record the related ACL left partial, with how many records each lost (R7).
     *
     * @return array<string, array{hidden: int}>
     */
    private function partialRelations(Request $request, Model $record): array
    {
        $partial = [];

        foreach (array_keys($record->getRelations()) as $relation) {
            if (! is_string($relation)) {
                continue;
            }

            $hidden = $this->relationAuthorizer()->hiddenCount($request, $record, $relation);

            if ($hidden > 0) {
                $partial[$relation] = ['hidden' => $hidden];
            }
        }

        return $partial;
    }

    private function relationAuthorizer(): RelationAuthorizer
    {
        return $this->relation_authorizer ?? resolve(RelationAuthorizer::class);
    }

    private function aggregateEngine(): AggregateEngine
    {
        return $this->aggregate_engine ?? resolve(AggregateEngine::class);
    }

    /**
     * The keys (`$key_column` values) of the related rows the caller may see, for a facet query that reads a
     * related table directly; null when nothing narrows them.
     *
     * @throws AuthorizationException when the caller may not select the related entity
     */
    private function visibleRelatedKeys(Request $request, Model $parent, Model $related, string $key_column): ?BaseQueryBuilder
    {
        return $this->relationAuthorizer()->visibleKeysQuery($request, $parent, $related, $key_column)?->toBase();
    }

    /**
     * Facet over a BelongsToMany/MorphToMany relation's pivot: keys are related model
     * ids and the double counter counts distinct parent rows per related key. Parent
     * ACL and filters are enforced through a bounded id subquery, never a join into
     * the aggregated query, so parent scopes cannot collide with related columns. A
     * relation facet's own selection is excluded from its filtered counts, keeping
     * cross-filtering live. Labels, search and sort resolve on the related table.
     */
    private function facetRelationValues(ListRequestData $base, FacetQuery $facet, string $permission_name): FacetPage
    {
        $model = $base->model;
        $relation = $this->resolveManyRelation($model, (string) $facet->relation);

        if ($relation === null) {
            return new FacetPage([], 0, $facet->page, $facet->perPage);
        }

        $pivot_table = $relation->getTable();
        $qualified_foreign = $pivot_table . '.' . $relation->getForeignPivotKeyName();
        $qualified_related = $pivot_table . '.' . $relation->getRelatedPivotKeyName();
        $related = $relation->getRelated();
        $related_key_name = $relation->getRelatedKeyName();
        $related_key = $related->getTable() . '.' . $related_key_name;

        // The related rows obey their own permission and ACL, as a loaded relation does.
        $related_visible = $this->visibleRelatedKeys($base->request, $model, $related, $related_key_name);

        // A `relation.column` label field is a locale-scoped translation join keyed
        // by the pivot's related key; a bare one is a column on the related table.
        $label_translation = $facet->labelField !== null
            ? $this->relationTranslationLabel($related, $facet->labelField)
            : null;
        $label_bare = $label_translation === null && $facet->labelField !== null && $facet->labelField !== ''
            ? $related->getTable() . '.' . $facet->labelField
            : null;
        $label = $label_translation !== null
            ? $label_translation['table'] . '.' . $label_translation['column']
            : $label_bare;

        $filtered_ids = fn (): BaseQueryBuilder => $this->relationParentIds($base->request, $model, $permission_name, $base->filters, $facet->relation);
        $acl_ids = fn (): BaseQueryBuilder => $this->relationParentIds($base->request, $model, $permission_name, null, null);

        // Aggregate over the pivot on the query builder (never Eloquent) so heavy
        // related models are not hydrated from a partial select. Related global
        // scopes (soft deletes) are honoured through a bounded id subquery, and the
        // related/translation tables are joined only when a label is needed.
        $pivot_query = fn (): BaseQueryBuilder => $related->getConnection()->query()
            ->from($pivot_table)
            ->whereIn($qualified_related, $related->newQuery()->toBase()->select($related_key_name))
            ->when($related_visible !== null, fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->whereIn($qualified_related, $related_visible))
            ->when(
                $relation instanceof MorphToMany,
                fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->where($pivot_table . '.' . $relation->getMorphType(), $relation->getMorphClass()),
            )
            ->when(
                $label_translation !== null,
                fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->leftJoin(
                    $label_translation['table'],
                    fn (JoinClause $join): JoinClause => $join
                        ->on($label_translation['table'] . '.' . $label_translation['foreign'], '=', $qualified_related)
                        ->where($label_translation['table'] . '.locale', '=', $label_translation['locale']),
                ),
            )
            ->when(
                $label_bare !== null,
                fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->leftJoin($related->getTable(), $related_key, '=', $qualified_related),
            );

        $searched = fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->when(
            $facet->search !== null,
            fn (BaseQueryBuilder $q): BaseQueryBuilder => $q->where($label ?? $qualified_related, 'like', '%' . $facet->search . '%'),
        );

        $distinct_values = (int) $searched($pivot_query()->whereIn($qualified_foreign, $filtered_ids()))
            ->distinct()
            ->count($qualified_related);

        $page_query = $searched($pivot_query()->whereIn($qualified_foreign, $filtered_ids()))
            ->groupBy($qualified_related)
            ->tap(static fn (BaseQueryBuilder $query): BaseQueryBuilder => self::selectFacetCounts($query, $qualified_related, $qualified_foreign));

        $this->orderRelationFacet($page_query, $qualified_related, $facet->sort, $label);

        $rows = $page_query->forPage($facet->page, $facet->perPage)->get();

        $page_keys = [];
        $counts = [];

        foreach ($rows as $row) {
            $page_keys[] = $row->facet_key;
            $counts[$row->facet_key] = (int) $row->aggregate;
        }

        $totals = $this->relationFacetTotals($pivot_query, $qualified_foreign, $qualified_related, $acl_ids(), $page_keys);
        $attributes = $this->resolveRelationFacetLabels($related, $related_key_name, $page_keys, $facet->fields);

        $values = array_map(static fn (mixed $value): array => [
            'key' => $value,
            'total' => $totals[$value] ?? 0,
            'count' => $counts[$value] ?? 0,
            'attributes' => $attributes[$value] ?? [],
        ], $page_keys);

        return new FacetPage(array_values($values), $distinct_values, $facet->page, $facet->perPage);
    }

    /**
     * Facet over a column reached through a single-hop to-one relation (e.g. group
     * by `place.country`): the parent rows are joined to the related table and
     * grouped by the related column, counting distinct parents per value. The value
     * is its own label, so no label resolution is needed. Parent ACL and filters are
     * enforced through a bounded id subquery, and the facet's own selection
     * (`<relation>.<column>`) is excluded to keep cross-filtering live.
     *
     * @param  array{related: Model, relatedTable: string, foreignKey: string, ownerKey: string, column: string}  $to_one
     */
    private function facetRelatedColumnValues(ListRequestData $base, FacetQuery $facet, string $permission_name, array $to_one): FacetPage
    {
        $model = $base->model;
        $table = $model->getTable();
        $qualified_pk = $table . '.' . $model->getKeyName();
        $qualified_group = $to_one['relatedTable'] . '.' . $to_one['column'];

        $filtered_ids = fn (): BaseQueryBuilder => $this->relationParentIds($base->request, $model, $permission_name, $base->filters, $facet->groupBy);

        // The related rows obey their own permission and ACL, as a loaded relation does.
        $related_visible = $this->visibleRelatedKeys($base->request, $model, $to_one['related'], $to_one['ownerKey']);
        $acl_ids = fn (): BaseQueryBuilder => $this->relationParentIds($base->request, $model, $permission_name, null, null);

        $joined = fn (): BaseQueryBuilder => $model->getConnection()->query()
            ->from($table)
            ->join($to_one['relatedTable'], $table . '.' . $to_one['foreignKey'], '=', $to_one['relatedTable'] . '.' . $to_one['ownerKey'])
            ->when($related_visible !== null, fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->whereIn($to_one['relatedTable'] . '.' . $to_one['ownerKey'], $related_visible));

        $searched = fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->when(
            $facet->search !== null,
            fn (BaseQueryBuilder $q): BaseQueryBuilder => $q->where($qualified_group, 'like', '%' . $facet->search . '%'),
        );

        $distinct_values = (int) $searched($joined()->whereIn($qualified_pk, $filtered_ids()))
            ->distinct()
            ->count($qualified_group);

        $page_query = $searched($joined()->whereIn($qualified_pk, $filtered_ids()))
            ->groupBy($qualified_group)
            ->tap(static fn (BaseQueryBuilder $query): BaseQueryBuilder => self::selectFacetCounts($query, $qualified_group, $qualified_pk));

        $this->orderRelationFacet($page_query, $qualified_group, $facet->sort, $qualified_group);

        $rows = $page_query->forPage($facet->page, $facet->perPage)->get();

        $page_keys = [];
        $counts = [];

        foreach ($rows as $row) {
            $page_keys[] = $row->facet_key;
            $counts[$row->facet_key] = (int) $row->aggregate;
        }

        $totals = [];

        if ($page_keys !== []) {
            $total_rows = $joined()
                ->whereIn($qualified_pk, $acl_ids())
                ->whereIn($qualified_group, $page_keys)
                ->groupBy($qualified_group)
                ->tap(static fn (BaseQueryBuilder $query): BaseQueryBuilder => self::selectFacetCounts($query, $qualified_group, $qualified_pk))
                ->get();

            foreach ($total_rows as $row) {
                $totals[$row->facet_key] = (int) $row->aggregate;
            }
        }

        $values = array_map(static fn (mixed $value): array => [
            'key' => $value,
            'total' => $totals[$value] ?? 0,
            'count' => $counts[$value] ?? 0,
            'attributes' => [$facet->groupBy => $value],
        ], $page_keys);

        return new FacetPage(array_values($values), $distinct_values, $facet->page, $facet->perPage);
    }

    /**
     * Fail fast when a facet's grouping target cannot be resolved to a real DB
     * column/relation, so a magic-accessor or typo yields a clear message instead of
     * a cryptic SQL error deep in the aggregate query.
     *
     * @param  array{related: Model, relatedTable: string, foreignKey: string, ownerKey: string, column: string}|null  $to_one
     */
    private function assertFacetResolvable(Model $model, FacetQuery $facet, ?array $to_one): void
    {
        if ($facet->relation !== null) {
            throw_if(
                $this->resolveManyRelation($model, $facet->relation) === null,
                InvalidArgumentException::class,
                sprintf("Facet relation '%s' is not a BelongsToMany/MorphToMany relation on %s.", $facet->relation, $model::class),
            );

            return;
        }

        if (str_contains($facet->groupBy, '.')) {
            throw_if(
                $to_one === null,
                InvalidArgumentException::class,
                sprintf("Facet groupBy '%s' is not a single-hop BelongsTo column on %s.", $facet->groupBy, $model::class),
            );

            $this->assertFacetColumnExists($model, $to_one['relatedTable'], $to_one['column'], $facet->groupBy);

            return;
        }

        $this->assertFacetColumnExists($model, $model->getTable(), $this->facetKey($facet->groupBy), $facet->groupBy);
    }

    /**
     * Assert a facet grouping column is a real column on its table (never a computed
     * accessor whose value lives on another entity).
     */
    private function assertFacetColumnExists(Model $model, string $table, string $column, string $group_by): void
    {
        throw_unless(
            $model->getConnection()->getSchemaBuilder()->hasColumn($table, $column),
            InvalidArgumentException::class,
            sprintf(
                "Facet groupBy '%s' resolves to column '%s.%s', which does not exist. If it is a computed accessor, group by its real column or relation path (e.g. 'place.country').",
                $group_by,
                $table,
                $column,
            ),
        );
    }

    /**
     * Resolve a `relation.column` group key to its single-hop to-one relation join,
     * or null when it is not a dotted path over a {@see BelongsTo}.
     *
     * @return array{related: Model, relatedTable: string, foreignKey: string, ownerKey: string, column: string}|null
     */
    private function resolveToOneColumn(Model $model, string $group_by): ?array
    {
        $dot = mb_strpos($group_by, '.');

        if ($dot === false || mb_strpos($group_by, '.', $dot + 1) !== false) {
            return null;
        }

        $relation_object = RelationGuard::relationOf($model->newInstance(), mb_substr($group_by, 0, $dot));

        if (! $relation_object instanceof BelongsTo) {
            return null;
        }

        return [
            'related' => $relation_object->getRelated(),
            'relatedTable' => $relation_object->getRelated()->getTable(),
            'foreignKey' => $relation_object->getForeignKeyName(),
            'ownerKey' => $relation_object->getOwnerKeyName(),
            'column' => mb_substr($group_by, $dot + 1),
        ];
    }

    /**
     * Bounded parent-id subquery: ACL plus the request filters (minus the facet's
     * own relation selection, when given), selecting only the parent key so it can
     * feed a `whereIn` without joining into the aggregated query.
     */
    private function relationParentIds(Request $request, Model $model, string $permission_name, ?FiltersGroup $filters, ?string $relation): BaseQueryBuilder
    {
        if ($filters instanceof FiltersGroup && $relation !== null) {
            $filters = $this->excludeFacetField($filters, $relation);
        }

        return $this->listedRowsQuery($request, $model, $permission_name, $filters)
            ->toBase()
            ->select($model->getTable() . '.' . $model->getKeyName());
    }

    /**
     * The rows of the model a list with these filters shows the caller: the row-level ACL, then the filters.
     *
     * @return Builder<Model>
     */
    private function listedRowsQuery(Request $request, Model $model, string $permission_name, ?FiltersGroup $filters): Builder
    {
        $query = $model->newQuery();
        $this->auth->applyAclFiltersToQuery($query, $permission_name);

        if ($filters instanceof FiltersGroup) {
            $relation_columns = [];
            $this->query_builder->applyFilters($query, $filters, $relation_columns, $this->relationAuthorizer(), $request);
        }

        return $query;
    }

    /**
     * Refuses, before anything is queried, a field of an aggregate request the engine may not read (spec 4.2, 4.5):
     * a measure field is a column of the entity itself; a group field is a column of the entity or of a single-hop
     * to-one relation to another table (`customer.country`); a group label is a column of the to-one relation whose
     * foreign key is the group field; a period field is a column of the entity. The caller must be able to read each of them, a
     * measure must suit its column, and a period field and the field of a time bucket must be date columns. The
     * sort names no field: it follows the first measure or the group.
     *
     * @throws AggregateException
     */
    private function assertAggregateFields(Model $model, AggregateQuery $query): void
    {
        foreach ($query->measures as $index => $measure) {
            if ($measure->field !== null) {
                $this->assertAggregateColumn($model, $model, $measure->field, $measure->field, 'measures.' . $index . '.field');
            }
        }

        $group = $query->group;

        if ($group instanceof AggregateGroup) {
            if (str_contains($group->field, '.')) {
                $to_one = $this->resolveToOneColumn($model, $group->field);

                // The group joins the related table without an alias, so a relation to the table itself cannot be read.
                if ($to_one !== null && $to_one['relatedTable'] === $model->getTable()) {
                    throw new AggregateException(
                        AggregateErrorCode::InvalidField,
                        sprintf('"%s" is a relation to the same table, which cannot be grouped on.', $group->field),
                        'group_by.field',
                    );
                }

                $this->assertAggregateColumn($model, $to_one['related'] ?? null, $to_one['column'] ?? '', $group->field, 'group_by.field');
            } else {
                $this->assertAggregateColumn($model, $model, $group->field, $group->field, 'group_by.field');
            }

            if ($group->label !== null) {
                $this->assertAggregateLabel($model, $group->field, $group->label);
            }
        }

        $period_field = null;

        if ($query->period !== null) {
            $period_field = $query->period['field'] ?? null;
            $period_field = is_string($period_field) ? $period_field : '';
            $this->assertAggregateColumn($model, $model, $period_field, $period_field, 'period.field');
        }

        foreach ($query->measures as $index => $measure) {
            $this->assertMeasurable($model, $measure, 'measures.' . $index . '.field');
            $this->assertReadableCurrency($model, $measure, 'measures.' . $index . '.field');
        }

        if ($group instanceof AggregateGroup && $group->bucket instanceof TimeBucket) {
            $this->assertTemporal($model, $group->field, 'group_by.field');
        }

        if ($period_field !== null) {
            $this->assertTemporal($model, $period_field, 'period.field');
        }
    }

    /**
     * The filters of an aggregate obey the rules of its other fields (spec 4.2), each refused under
     * `filters.<property>`: a property of the entity itself exists first, as a column, a JSON path of one or a
     * property the filters read elsewhere ({@see ModelPropertyResolver}), and then the caller must be able to read
     * every name of the path of a property, through its relations. Checked before the relations the filters name
     * are authorized, whose guards refuse an unreadable column with the exception they raise for a name that is
     * not a relation.
     *
     * @throws AggregateException INVALID_FIELD when a property of the entity is none of those, UNREADABLE_FIELD when the caller may not read a name of a path
     */
    private function assertAggregateFilters(Model $model, FiltersGroup $filters): void
    {
        foreach (self::filterProperties($filters) as $property) {
            $field = 'filters.' . $property;

            if (
                ! str_contains($property, '.')
                && ! ColumnKinds::exists($model, Str::before($property, '->'))
                && ModelPropertyResolver::resolve($model, $property) === null
            ) {
                throw $this->unknownAggregateField($property, $field);
            }

            $this->assertReadableAggregatePath($model, $property, $field);
        }
    }

    /**
     * A period is measured on, and a time bucket cuts, a date or date-time column of the entity itself (spec 4.4).
     *
     * @throws AggregateException INVALID_FIELD
     */
    private function assertTemporal(Model $model, string $column, string $field): void
    {
        if (ColumnKinds::of($model, $column) !== ColumnKind::Temporal) {
            throw new AggregateException(
                AggregateErrorCode::InvalidField,
                sprintf('"%s" is not a date column of the entity: a period and a time bucket need a column of dates.', $column),
                $field,
            );
        }
    }

    /**
     * @param  Model|null  $owner  The model whose table holds the column; null when the path reaches no table.
     * @param  string  $path  The field as the request names it, read by the caller from the entity.
     * @param  string  $field  The place of the field in the request, for the error.
     *
     * @throws AggregateException INVALID_FIELD when the column is not on the table, UNREADABLE_FIELD when the caller may not read the path
     */
    private function assertAggregateColumn(Model $model, ?Model $owner, string $column, string $path, string $field): void
    {
        if (! $owner instanceof Model || ! ColumnKinds::exists($owner, $column)) {
            throw $this->unknownAggregateField($path, $field);
        }

        $this->assertReadableAggregatePath($model, $path, $field);
    }

    /**
     * A group label is a column of the to-one relation whose foreign key is the group field (spec 4.7): a
     * `BelongsTo`, or a label source the model declares. It is judged as the label resolver will read it: a
     * declared source whose translation resolves ({@see facetLabelSourceTranslation()}, which the resolver calls
     * on the same related model) reads its translation column, so that column is the only one a request may name
     * through it; any other target, a declared source whose translation does not resolve included, reads the
     * column of the related model.
     *
     * @throws AggregateException
     */
    private function assertAggregateLabel(Model $model, string $group_field, string $label): void
    {
        $target = $this->resolveLabelRelation($model, $group_field, $label);

        if ($target === null) {
            throw $this->unknownAggregateField($label, 'group_by.label');
        }

        $source = $model instanceof ProvidesFacetLabelSources ? ($model->facetLabelSources()[Str::before($label, '.')] ?? null) : null;
        $translation = $source instanceof FacetLabelSource
            && $group_field === $this->facetKey($source->foreignKey)
            && $target['related'] instanceof $source->relatedClass
                ? $this->facetLabelSourceTranslation($target['related'], $source)
                : null;

        $exists = $translation !== null
            ? $target['column'] === $translation['column']
            : ColumnKinds::exists($target['related'], $target['column']);

        if (! $exists) {
            throw $this->unknownAggregateField($label, 'group_by.label');
        }

        $this->assertReadableAggregatePath($model, $label, 'group_by.label');
    }

    /**
     * @throws AggregateException UNREADABLE_FIELD when the caller may not read the path
     */
    private function assertReadableAggregatePath(Model $model, string $path, string $field): void
    {
        try {
            ReadableColumnGuard::assertReadablePath($model, $path);
        } catch (InvalidArgumentException) {
            throw new AggregateException(AggregateErrorCode::UnreadableField, sprintf('"%s" cannot be read by this caller.', $path), $field);
        }
    }

    private function unknownAggregateField(string $path, string $field): AggregateException
    {
        return new AggregateException(AggregateErrorCode::InvalidField, sprintf('"%s" is not a column this aggregate can read.', $path), $field);
    }

    /**
     * The currency column the engine reads beside an amount ({@see CurrencyCheck::columnOf()}) is read on behalf of
     * the caller: its values reach the result as `meta.currency`, `meta.currencies` and the warnings. When the
     * caller may not read it the measure is refused, since a figure whose currencies cannot be checked may add
     * amounts of more than one currency. A `count`, a date and a key read no currency.
     *
     * @throws AggregateException UNREADABLE_FIELD
     */
    private function assertReadableCurrency(Model $model, AggregateMeasure $measure, string $field): void
    {
        $currency = CurrencyCheck::columnOf($model, $measure);

        if ($currency === null || ReadableColumnGuard::isReadable($model, $currency)) {
            return;
        }

        throw new AggregateException(
            AggregateErrorCode::UnreadableField,
            sprintf('The currency of "%s" cannot be read by this caller, so the figure cannot be checked for mixed currencies.', $measure->field),
            $field,
        );
    }

    /**
     * A measure suits its column (spec 4.5): `count` any column, `min` and `max` a numeric or temporal one, `sum` and
     * `avg` a numeric one that is not a key.
     *
     * @throws AggregateException NOT_MEASURABLE
     */
    private function assertMeasurable(Model $model, AggregateMeasure $measure, string $field): void
    {
        if ($measure->field === null) {
            return;
        }

        $kind = ColumnKinds::of($model, $measure->field);

        $refusal = match ($measure->fn) {
            'min', 'max' => $kind === ColumnKind::Other ? 'min and max need a column of numbers or dates' : null,
            'sum', 'avg' => $kind !== ColumnKind::Numeric || ColumnKinds::isKey($model, $measure->field) ? 'sum and avg need a column of numbers that is not a key' : null,
            default => null,
        };

        if ($refusal !== null) {
            throw new AggregateException(
                AggregateErrorCode::NotMeasurable,
                sprintf('"%s" cannot be measured with %s: %s.', $measure->field, $measure->fn, $refusal),
                $field,
            );
        }
    }

    /**
     * `total` per related key: the distribution ignoring the request filters (ACL
     * only), restricted to the page's keys so it stays bounded.
     *
     * @param  callable(): BaseQueryBuilder  $pivot_query
     * @param  list<mixed>  $page_keys
     * @return array<mixed, int>
     */
    private function relationFacetTotals(callable $pivot_query, string $qualified_foreign, string $qualified_related, BaseQueryBuilder $acl_ids, array $page_keys): array
    {
        if ($page_keys === []) {
            return [];
        }

        $rows = $pivot_query()
            ->whereIn($qualified_foreign, $acl_ids)
            ->whereIn($qualified_related, $page_keys)
            ->groupBy($qualified_related)
            ->tap(static fn (BaseQueryBuilder $query): BaseQueryBuilder => self::selectFacetCounts($query, $qualified_related, $qualified_foreign))
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $totals[$row->facet_key] = (int) $row->aggregate;
        }

        return $totals;
    }

    /**
     * Resolve display fields for a relation facet's page keys as bounded reads over
     * the related table. Base columns only here; a translated label column is
     * resolved by {@see resolveTranslatedRelationLabels} in the caller.
     *
     * @param  list<mixed>  $page_keys
     * @param  list<string>  $fields
     * @return array<mixed, array<string, mixed>>
     */
    private function resolveRelationFacetLabels(Model $related, string $related_key, array $page_keys, array $fields): array
    {
        if ($fields === [] || $page_keys === []) {
            return [];
        }

        $columns = [];
        $translation_fields = [];

        foreach ($fields as $field) {
            if (! str_contains($field, '.')) {
                $columns[] = $field;

                continue;
            }

            $translation = $this->relationTranslationLabel($related, $field);

            if ($translation !== null) {
                $translation_fields[] = ['field' => $field, 'translation' => $translation];
            }
        }

        $resolved = [];

        $this->resolveRelationBaseLabels($related, $related_key, $page_keys, array_values(array_unique($columns)), $resolved);

        foreach ($translation_fields as $spec) {
            $this->resolveTranslatedRelationLabel($page_keys, $spec['field'], $spec['translation'], $resolved);
        }

        return $resolved;
    }

    /**
     * @param  list<mixed>  $page_keys
     * @param  list<string>  $columns
     * @param  array<mixed, array<string, mixed>>  $resolved
     */
    private function resolveRelationBaseLabels(Model $related, string $related_key, array $page_keys, array $columns, array &$resolved): void
    {
        if ($columns === []) {
            return;
        }

        foreach ($columns as $column) {
            $this->assertFacetValue($related, $column);
        }

        $this->assertFacetColumns($related, $columns);

        // Read on the query builder (applying the related scopes, never Eloquent
        // hydration) so a heavy related model is not built from a partial select.
        $rows = $related->newQuery()
            ->toBase()
            ->whereIn($related->getTable() . '.' . $related_key, $page_keys)
            ->get(array_values(array_unique([$related_key, ...$columns])));

        foreach ($rows as $row) {
            $value = $row->{$related_key};

            foreach ($columns as $column) {
                $resolved[$value] ??= [];
                $resolved[$value][$column] ??= $row->{$column};
            }
        }
    }

    /**
     * Resolve a locale-scoped translated label for a relation facet's page keys in
     * one bounded read over the translation table.
     *
     * @param  list<mixed>  $page_keys
     * @param  array{model: Model, table: string, foreign: string, column: string, locale: string}  $translation
     * @param  array<mixed, array<string, mixed>>  $resolved
     */
    private function resolveTranslatedRelationLabel(array $page_keys, string $field, array $translation, array &$resolved): void
    {
        $this->readDisplayFields($translation['model'], [$translation['column']], static function () use ($page_keys, $field, $translation, &$resolved): void {
            $rows = $translation['model']->newQuery()
                ->whereIn($translation['foreign'], $page_keys)
                ->where('locale', $translation['locale'])
                ->get([$translation['foreign'], $translation['column']]);

            foreach ($rows as $row) {
                $value = $row->{$translation['foreign']};
                $resolved[$value] ??= [];
                $resolved[$value][$field] ??= $row->{$translation['column']};
            }
        });
    }

    /**
     * Parse a `relation.column` label spec into a locale-scoped translation join
     * target when `relation` is a {@see HasMany} translation relation on the related
     * model; null otherwise.
     *
     * @return array{model: Model, table: string, foreign: string, column: string, locale: string}|null
     */
    private function relationTranslationLabel(Model $related, string $spec): ?array
    {
        $dot = mb_strpos($spec, '.');

        if ($dot === false || mb_strpos($spec, '.', $dot + 1) !== false) {
            return null;
        }

        $relation_object = RelationGuard::relationOf($related->newInstance(), mb_substr($spec, 0, $dot));

        if (! $relation_object instanceof HasMany) {
            return null;
        }

        $translation_model = $relation_object->getRelated();

        return [
            'model' => $translation_model,
            'table' => $translation_model->getTable(),
            'foreign' => $relation_object->getForeignKeyName(),
            'column' => mb_substr($spec, $dot + 1),
            'locale' => LocaleContext::get(),
        ];
    }

    /**
     * Reflectively resolve a BelongsToMany/MorphToMany relation by name, or null
     * when it is absent, of another kind, or black-listed (a hierarchy or history relation
     * must never be exposed as a facet).
     */
    private function resolveManyRelation(Model $model, string $relation): ?BelongsToMany
    {
        if ($relation === '' || QueryBuilder::isBlackListedPath($relation)) {
            return null;
        }

        $object = RelationGuard::relationOf($model->newInstance(), $relation);

        return $object instanceof BelongsToMany ? $object : null;
    }

    /**
     * Order a relation facet's page: by the grouped count, the related key, or a
     * related label column (a real column in this joined query, so no subquery is
     * needed). A key tiebreak keeps count paging deterministic.
     */
    private function orderRelationFacet(BaseQueryBuilder $query, string $key, FacetSort $sort, ?string $label): void
    {
        // The label column is joined but not grouped: order by its per-group MIN so the
        // query stays valid under MySQL's only_full_group_by (one label per key anyway).
        $label_expression = $label !== null && $label !== $key
            ? 'min(' . $query->getGrammar()->wrap($label) . ')'
            : null;

        match ($sort) {
            FacetSort::CountDesc => $query->orderByRaw('aggregate desc')->orderBy($key),
            FacetSort::CountAsc => $query->orderByRaw('aggregate asc')->orderBy($key),
            FacetSort::KeyAsc => $query->orderBy($key),
            FacetSort::KeyDesc => $query->orderByDesc($key),
            FacetSort::LabelAsc => $label_expression !== null ? $query->orderByRaw($label_expression . ' asc')->orderBy($key) : $query->orderBy($label ?? $key),
            FacetSort::LabelDesc => $label_expression !== null ? $query->orderByRaw($label_expression . ' desc')->orderByDesc($key) : $query->orderByDesc($label ?? $key),
        };
    }

    /**
     * Validate the relation-sync payload against the model's whitelist and shape,
     * before any write, and normalize the id lists. A relation whose related entity
     * the writer may not read cannot be synced at all (spec 8.2).
     *
     * @param  array<string, mixed>  $relations
     *
     * @throws UnexpectedValueException when a relation is not whitelisted or is not many-to-many
     * @throws AuthorizationException when the writer may not read the related entity of a relation
     *
     * @return array<string, list<int>>
     */
    private function resolveSyncableRelations(Model $model, array $relations, Request $request): array
    {
        if ($relations === []) {
            return [];
        }

        $whitelist = $model instanceof ProvidesSyncableRelations ? $model->syncableRelations() : [];

        $resolved = [];

        foreach ($relations as $name => $ids) {
            throw_unless(
                is_string($name) && in_array($name, $whitelist, true),
                UnexpectedValueException::class,
                sprintf("Relation '%s' is not syncable on %s.", (string) $name, $model->getTable()),
            );

            $relation = $model->{$name}();

            throw_unless(
                $relation instanceof BelongsToMany,
                UnexpectedValueException::class,
                sprintf("Relation '%s' on %s is not a many-to-many relation.", $name, $model->getTable()),
            );
            throw_unless(
                $this->relationAuthorizer()->isReadable($request, $model, $relation->getRelated()),
                AuthorizationException::class,
                sprintf('User not allowed to read %s through %s', $relation->getRelated()->getTable(), $model->getTable()),
            );

            $resolved[$name] = $this->normalizeRelationIds(is_array($ids) ? $ids : []);
        }

        return $resolved;
    }

    /**
     * Refuses the save when a relation it syncs no longer holds the related records the client loaded, compared on the
     * records the writer can read, order ignored (D40). A relation without an expected membership is not compared.
     *
     * @param  array<string, mixed>  $expected
     *
     * @throws MembershipConflictException
     */
    private function assertExpectedMembership(Request $request, Model $record, array $expected): void
    {
        foreach ($expected as $name => $ids) {
            $relation = $record->{$name}();

            if (! $relation instanceof BelongsToMany || ! is_array($ids)) {
                continue;
            }

            $normalize = static function (array $values): array {
                $strings = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $values);
                sort($strings);

                return array_values(array_unique($strings));
            };
            $current = $this->readableAttachedIds($request, $record, $relation);

            throw_if(
                $normalize($ids) !== $normalize($current),
                new MembershipConflictException($name, array_values($ids), $current),
            );
        }
    }

    /**
     * The ids attached through a relation that the writer can read: what a form showed it.
     *
     * @param  BelongsToMany<Model, Model>  $relation
     * @return list<int|string>
     */
    private function readableAttachedIds(Request $request, Model $record, BelongsToMany $relation): array
    {
        /** @var list<int|string> $attached */
        $attached = $relation->newPivotQuery()->pluck($relation->getRelatedPivotKeyName())->all();
        $related = $relation->getRelated();
        $key = $relation->getRelatedKeyName();
        $visible = $this->relationAuthorizer()->visibleKeysQuery($request, $record, $related, $key);

        if (! $visible instanceof Builder || $attached === []) {
            return $attached;
        }

        /** @var list<int|string> $readable */
        return $related->newQueryWithoutScopes()
            ->whereIn($related->qualifyColumn($key), $attached)
            ->whereIn($related->qualifyColumn($key), $visible->toBase())
            ->pluck($key)
            ->all();
    }

    /**
     * Takes the `translations` of a write off the changes when the model has them, to be staged on the record: they
     * are not fillable columns, and left in the changes they would be discarded with a 200 that says "saved".
     *
     * @param  array<string, mixed>  $changes
     * @return array<array-key, mixed>
     */
    private function takeTranslations(Model $model, array &$changes): array
    {
        if (! $model instanceof ITranslatableModel || ! is_array($changes['translations'] ?? null)) {
            return [];
        }

        $translations = $changes['translations'];
        unset($changes['translations']);

        return $translations;
    }

    /**
     * Whether a write sets the validity dates of a record to something else than it holds, and so needs the `publish`
     * permission. The approval decides whether the change takes effect; this decides who may ask for it. A request
     * that sends the dates back as they are (a form does) asks for nothing; a new record with a date asks for it.
     * The comparison runs on a copy, so that the record about to be written is left as it is.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws AuthorizationException when the writer does not hold `publish` on the model
     */
    private function assertPublishAllowed(Request $request, Model $record, array $changes): void
    {
        if (! $record instanceof IValidatableModel) {
            return;
        }

        $keys = [$record::validFromKey(), $record::validToKey()];
        $sent = array_intersect_key($changes, array_flip($keys));

        if (! $record->exists) {
            $sent = array_filter($sent, static fn (mixed $date): bool => $date !== null);
        }

        if ($sent === []) {
            return;
        }

        $probe = $record->newInstance();
        $probe->setRawAttributes($record->exists ? $record->getAttributes() : [], true);
        $probe->forceFill($sent);

        if (! $probe->isDirty($keys)) {
            return;
        }

        $this->auth->ensurePermission($request, $record->getTable(), 'publish', $record->getConnectionName());
    }

    /**
     * A relation sync is a write to the record that changes none of its columns, and the save guards of a model (its
     * lock, a deletion waiting for approval, the approval of a live content) hang on a dirty column. Asks them the
     * same question before the sync.
     *
     * @throws LockedModelException when somebody else holds the record, or it is frozen
     */
    private function assertRelationSyncAllowed(Model $record): void
    {
        throw_if(
            method_exists($record, 'blocksWritesByCurrentUser') && $record->blocksWritesByCurrentUser(),
            LockedModelException::class,
            'This model is locked',
        );

        if (method_exists($record, 'assertRelationSyncAllowed')) {
            $record->assertRelationSyncAllowed();
        }
    }

    /**
     * Sync each already-validated relation on a record from its list of ids.
     *
     * @param  array<string, list<int>>  $relations
     *
     * @throws AuthorizationException when a submitted id is outside the related records the writer can read
     */
    private function syncModelRelations(Request $request, Model $record, array $relations): void
    {
        $this->syncRelationTargets($record, $this->relationSyncTargets($request, $record, $relations));
    }

    /**
     * The membership each relation is synced to: the submitted ids plus the attached records the writer cannot read.
     *
     * @param  array<string, list<int>>  $relations
     * @return array<string, list<int>>
     */
    private function relationSyncTargets(Request $request, Model $record, array $relations): array
    {
        $targets = [];

        foreach ($relations as $name => $ids) {
            $relation = $record->{$name}();

            if ($relation instanceof BelongsToMany) {
                $targets[$name] = $this->syncTarget($request, $record, $relation, $ids);
            }
        }

        return $targets;
    }

    /**
     * @param  array<string, list<int>>  $targets
     */
    private function syncRelationTargets(Model $record, array $targets): void
    {
        foreach ($targets as $name => $ids) {
            $relation = $record->{$name}();

            if ($relation instanceof BelongsToMany) {
                $relation->sync($ids);
            }
        }
    }

    /**
     * The ids a relation is synced to: the submitted ids plus the attached records the writer cannot read, so a
     * hidden record is never detached and its pivot row is never touched. Additions and removals are thus
     * computed on the visible subset (spec 8.2). With no ACL narrowing the related entity, the submitted ids
     * are the target as they are.
     *
     * @param  BelongsToMany<Model, Model>  $relation
     * @param  list<int>  $submitted
     *
     * @throws AuthorizationException when a submitted id is outside the readable set, whether it is hidden or does not exist
     *
     * @return list<int>
     */
    private function syncTarget(Request $request, Model $record, BelongsToMany $relation, array $submitted): array
    {
        $related = $relation->getRelated();
        $key = $relation->getRelatedKeyName();
        $visible = $this->relationAuthorizer()->visibleKeysQuery($request, $record, $related, $key);

        if (! $visible instanceof Builder) {
            return $submitted;
        }

        $readable = static fn (array $ids): Builder => $related->newQueryWithoutScopes()
            ->whereIn($related->qualifyColumn($key), $ids)
            ->whereIn($related->qualifyColumn($key), $visible->toBase());

        $unreadable = $submitted !== [] && $readable($submitted)->count() !== count($submitted);

        throw_if(
            $unreadable,
            AuthorizationException::class,
            sprintf('User not allowed to attach records of %s they cannot read', $related->getTable()),
        );

        /** @var list<int|string> $attached */
        $attached = $relation->newPivotQuery()->pluck($relation->getRelatedPivotKeyName())->all();

        if ($attached === []) {
            return $submitted;
        }

        $readable_attached = array_map(static fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $readable($attached)->pluck($key)->all());
        $hidden = array_values(array_filter(
            $attached,
            static fn (int|string $id): bool => ! in_array((string) $id, $readable_attached, true),
        ));

        return array_values(array_unique([...$submitted, ...array_map(static fn (int|string $id): int => (int) $id, $hidden)]));
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int>
     */
    private function normalizeRelationIds(array $ids): array
    {
        return array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $ids)));
    }

    /**
     * @param  array{related: Model, relatedTable: string, ownerKey: string, column: string}|null  $label_relation
     */
    private function orderFacetPage(BaseQueryBuilder $query, string $base_table, string $key, FacetSort $sort, ?array $label_relation): void
    {
        match ($sort) {
            // A stable key tiebreak keeps paging deterministic when counts tie.
            FacetSort::CountDesc => $query->orderByRaw('count(*) desc')->orderBy($key),
            FacetSort::CountAsc => $query->orderByRaw('count(*) asc')->orderBy($key),
            FacetSort::KeyAsc => $query->orderBy($key),
            FacetSort::KeyDesc => $query->orderByDesc($key),
            FacetSort::LabelAsc => $this->orderFacetByLabel($query, $base_table, $key, $label_relation, 'asc'),
            FacetSort::LabelDesc => $this->orderFacetByLabel($query, $base_table, $key, $label_relation, 'desc'),
        };
    }

    /**
     * Order a grouped facet page by a relation label without joining: a
     * correlated subquery yields each group's label (the label is functionally
     * dependent on the group key, so one row). With no resolvable label relation
     * it falls back to the key, so a label sort never silently does nothing.
     *
     * @param  array{related: Model, relatedTable: string, ownerKey: string, column: string}|null  $label_relation
     * @param  'asc'|'desc'  $direction
     */
    private function orderFacetByLabel(BaseQueryBuilder $query, string $base_table, string $key, ?array $label_relation, string $direction): void
    {
        if ($label_relation === null) {
            $query->orderBy($key, $direction);

            return;
        }

        if (isset($label_relation['translation'])) {
            // Translated label: the translation row is keyed by the group key.
            $translation = $label_relation['translation'];
            $subquery = $translation['model']->newQuery()
                ->select($translation['column'])
                ->where('locale', $translation['locale'])
                ->whereColumn($translation['model']->getTable() . '.' . $translation['foreign'], $base_table . '.' . $key)
                ->limit(1)
                ->toBase();

            $query->orderBy($subquery, $direction);

            return;
        }

        $subquery = $label_relation['related']->newQuery()
            ->select($label_relation['column'])
            ->whereColumn($label_relation['relatedTable'] . '.' . $label_relation['ownerKey'], $base_table . '.' . $key)
            ->limit(1)
            ->toBase();

        $query->orderBy($subquery, $direction);
    }

    /**
     * Resolve a `relation.column` label target to its single-hop BelongsTo — only
     * when the relation's foreign key is the facet's group key, so the label can
     * be reached from the group key alone.
     *
     * @return array{related: Model, relatedTable: string, ownerKey: string, column: string}|null
     */
    private function resolveLabelRelation(Model $model, string $key, string $label_field): ?array
    {
        $dot = mb_strpos($label_field, '.');

        if ($dot === false || mb_strpos($label_field, '.', $dot + 1) !== false) {
            return null;
        }

        $relation = mb_substr($label_field, 0, $dot);
        $target = $this->labelRelationTarget($model, $key, $relation);

        return $target === null ? null : [...$target, 'column' => mb_substr($label_field, $dot + 1)];
    }

    /**
     * Resolve the label target a facet's group key can reach in a single hop:
     * either a declared {@see BelongsTo} whose foreign key is the group key, or a
     * {@see FacetLabelSource} the model registers for a foreign key exposed without
     * a relation (e.g. through an accessor). Both are keyed by the group key alone,
     * so no join enters the aggregated query.
     *
     * @return array{related: Model, relatedTable: string, ownerKey: string}|null
     */
    private function labelRelationTarget(Model $model, string $key, string $relation): ?array
    {
        // A model-declared source wins: it is an explicit choice and can express a
        // translated label that a BelongsTo alone cannot.
        $declared = $this->declaredLabelTarget($model, $key, $relation);

        if ($declared !== null) {
            return $declared;
        }

        if (method_exists($model, $relation)) {
            $relation_object = RelationGuard::relationOf($model->newInstance(), $relation);

            if ($relation_object instanceof BelongsTo && $key === $this->facetKey($relation_object->getForeignKeyName())) {
                $related = $relation_object->getRelated();

                return [
                    'related' => $related,
                    'relatedTable' => $related->getTable(),
                    'ownerKey' => $relation_object->getOwnerKeyName(),
                ];
            }
        }

        return null;
    }

    /**
     * Build a label target from a model-declared {@see FacetLabelSource} when its
     * foreign key is the facet's group key.
     *
     * @return array{related: Model, relatedTable: string, ownerKey: string}|null
     */
    private function declaredLabelTarget(Model $model, string $key, string $relation): ?array
    {
        if (! $model instanceof ProvidesFacetLabelSources) {
            return null;
        }

        $source = $model->facetLabelSources()[$relation] ?? null;

        if (! $source instanceof FacetLabelSource || $key !== $this->facetKey($source->foreignKey)) {
            return null;
        }

        $related = new $source->relatedClass;

        if (! $related instanceof Model) {
            return null;
        }

        $target = [
            'related' => $related,
            'relatedTable' => $related->getTable(),
            'ownerKey' => $source->ownerKey,
        ];

        $translation = $this->facetLabelSourceTranslation($related, $source);

        if ($translation !== null) {
            $target['translation'] = $translation;
        }

        return $target;
    }

    /**
     * Resolve a declared source's locale-scoped translation target (the related
     * model's HasMany translation relation), keyed by the facet group key since the
     * translation's foreign key equals the related id equals the group key value.
     *
     * @return array{model: Model, foreign: string, column: string, locale: string}|null
     */
    private function facetLabelSourceTranslation(Model $related, FacetLabelSource $source): ?array
    {
        if ($source->translationRelation === null || $source->translationColumn === null) {
            return null;
        }

        if (! method_exists($related, $source->translationRelation)) {
            return null;
        }

        try {
            $relation_object = $related->{$source->translationRelation}();
        } catch (Throwable) {
            return null;
        }

        if (! $relation_object instanceof HasMany) {
            return null;
        }

        return [
            'model' => $relation_object->getRelated(),
            'foreign' => $relation_object->getForeignKeyName(),
            'column' => $source->translationColumn,
            'locale' => LocaleContext::get(),
        ];
    }

    /**
     * `total` per key: the value distribution ignoring the request filters (ACL
     * only), restricted to the page's keys so it stays bounded.
     *
     * @param  list<mixed>  $page_keys
     * @return array<mixed, int>
     */
    private function facetTotals(Model $model, string $permission_name, string $key, array $page_keys): array
    {
        if ($page_keys === []) {
            return [];
        }

        $query = $model->newQuery();
        $this->auth->applyAclFiltersToQuery($query, $permission_name);

        $rows = $query->toBase()
            ->reorder()
            ->select($key)
            ->selectRaw('count(*) as aggregate')
            ->whereIn($key, $page_keys)
            ->groupBy($key)
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $totals[$row->{$key}] = (int) $row->aggregate;
        }

        return $totals;
    }

    /**
     * The key≠label second step: resolve the requested display fields per key in
     * bounded reads over the page's keys — never a join into the aggregated query,
     * so `GROUP BY` stays on one portable column. Base-table columns resolve
     * directly; a single-dot `relation.column` resolves through a single-hop
     * {@see BelongsTo} whose foreign key is the facet key (e.g. group by
     * `license_id`, label `license.uuid`). Multi-hop paths and non-BelongsTo
     * relations are skipped; label search/sort remain deferred.
     *
     * @param  list<mixed>  $page_keys
     * @param  list<string>  $fields
     * @return array<mixed, array<string, mixed>>
     */
    private function resolveFacetLabels(Model $model, string $key, array $page_keys, array $fields, Request $request): array
    {
        if ($fields === [] || $page_keys === []) {
            return [];
        }

        $columns = [];
        $relation_fields = [];

        foreach ($fields as $field) {
            $dot = mb_strpos($field, '.');

            if ($dot === false) {
                $columns[] = $field;

                continue;
            }

            // Single-hop only: a second dot is a multi-hop path, deferred.
            if (mb_strpos($field, '.', $dot + 1) !== false) {
                continue;
            }

            $relation = mb_substr($field, 0, $dot);
            $relation_fields[$relation][] = ['field' => $field, 'column' => mb_substr($field, $dot + 1)];
        }

        $resolved = [];

        $this->resolveBaseColumnLabels($model, $key, $page_keys, array_values(array_unique($columns)), $resolved);

        foreach ($relation_fields as $relation => $specs) {
            $this->resolveRelationLabels($request, $model, $key, $page_keys, $relation, $specs, $resolved);
        }

        return $resolved;
    }

    /**
     * @param  list<mixed>  $page_keys
     * @param  list<string>  $columns
     * @param  array<mixed, array<string, mixed>>  $resolved
     */
    private function resolveBaseColumnLabels(Model $model, string $key, array $page_keys, array $columns, array &$resolved): void
    {
        if ($columns === []) {
            return;
        }

        $this->readDisplayFields($model, $columns, static function () use ($model, $key, $page_keys, $columns, &$resolved): void {
            // Only columns of the row are read: the relations the model loads on its own stay out.
            $rows = $model->newQuery()
                ->setEagerLoads([])
                ->whereIn($key, $page_keys)
                ->get(array_values(array_unique([$key, ...$columns])));

            foreach ($rows as $row) {
                $value = $row->{$key};

                foreach ($columns as $column) {
                    $resolved[$value] ??= [];
                    $resolved[$value][$column] ??= $row->{$column};
                }
            }
        });
    }

    /**
     * @param  list<mixed>  $page_keys
     * @param  list<array{field: string, column: string}>  $specs
     * @param  array<mixed, array<string, mixed>>  $resolved
     */
    private function resolveRelationLabels(Request $request, Model $model, string $key, array $page_keys, string $relation, array $specs, array &$resolved): void
    {
        // Only a single-hop label target whose key is the facet key can be resolved
        // from the page's keys without a join (a BelongsTo or a declared source).
        $target = $this->labelRelationTarget($model, $key, $relation);

        if ($target === null) {
            return;
        }

        // The label is read on the related entity: its permission and ACL apply, and a hidden record gives no label.
        $visible = $this->visibleRelatedKeys($request, $model, $target['related'], $target['ownerKey']);

        if (isset($target['translation'])) {
            $this->resolveTranslatedFacetLabels($target['translation'], $page_keys, $specs, $resolved, $visible);

            return;
        }

        $owner_key = $target['ownerKey'];
        $columns = array_column($specs, 'column');

        $this->readDisplayFields($target['related'], $columns, static function () use ($target, $owner_key, $page_keys, $visible, $columns, $specs, &$resolved): void {
            $related = $target['related']->newQuery()
                ->setEagerLoads([])
                ->whereIn($owner_key, $page_keys)
                ->when($visible !== null, fn (Builder $query): Builder => $query->whereIn($owner_key, $visible))
                ->get(array_values(array_unique([$owner_key, ...$columns])))
                ->keyBy($owner_key);

            foreach ($page_keys as $page_key) {
                $row = $related->get($page_key);

                foreach ($specs as $spec) {
                    $resolved[$page_key] ??= [];
                    $resolved[$page_key][$spec['field']] = $row?->{$spec['column']};
                }
            }
        });
    }

    /**
     * Resolve a base-column FK facet's translated labels for the page keys: the
     * translation row is keyed by the group key, so one bounded locale-scoped read
     * fills every requested field with the translated column.
     *
     * @param  array{model: Model, foreign: string, column: string, locale: string}  $translation
     * @param  list<mixed>  $page_keys
     * @param  list<array{field: string, column: string}>  $specs
     * @param  array<mixed, array<string, mixed>>  $resolved
     * @param  BaseQueryBuilder|null  $visible  the related keys the caller may see; null when nothing narrows them
     */
    private function resolveTranslatedFacetLabels(array $translation, array $page_keys, array $specs, array &$resolved, ?BaseQueryBuilder $visible = null): void
    {
        $this->assertFacetValue($translation['model'], $translation['column']);

        $rows = $translation['model']->newQuery()
            ->whereIn($translation['foreign'], $page_keys)
            ->when($visible !== null, fn (Builder $query): Builder => $query->whereIn($translation['foreign'], $visible))
            ->where('locale', $translation['locale'])
            ->get([$translation['foreign'], $translation['column']])
            ->keyBy($translation['foreign']);

        foreach ($page_keys as $page_key) {
            $row = $rows->get($page_key);

            foreach ($specs as $spec) {
                $resolved[$page_key] ??= [];
                $resolved[$page_key][$spec['field']] = $row?->{$translation['column']};
            }
        }
    }

    /**
     * Rebuild a FiltersGroup without the nodes targeting the given facet field, so a
     * facet's own selection does not suppress the counts of its other values.
     */
    private function excludeFacetField(FiltersGroup $filters, string $field): FiltersGroup
    {
        $kept = [];

        foreach ($filters->filters as $node) {
            if ($node instanceof FiltersGroup) {
                $kept[] = $this->excludeFacetField($node, $field);

                continue;
            }

            if ($node instanceof Filter && $this->facetFieldMatches($node->property, $field)) {
                continue;
            }

            $kept[] = $node;
        }

        return new FiltersGroup($kept, $filters->operator);
    }

    private function facetFieldMatches(string $property, string $field): bool
    {
        if ($property === $field) {
            return true;
        }

        // Relation facet: the field is the relation name and its selection targets a
        // column on it (field `categories`, property `categories.id`), so the whole
        // relation membership filter is the facet's own selection.
        if (str_contains($property, '.') && $field === mb_strstr($property, '.', true)) {
            return true;
        }

        return $this->facetKey($property) === $this->facetKey($field);
    }

    /**
     * The bare column name (last dot segment) used as the facet's response key.
     */
    private function facetKey(string $field): string
    {
        $position = mb_strrpos($field, '.');

        return $position === false ? $field : mb_substr($field, $position + 1);
    }

    /**
     * @param  array<int, string>  $key_columns
     * @return array{id: mixed, updated_at: string|null}
     */
    private function mapFreshnessRow(object $row, array $key_columns, ?string $updated_at_column): array
    {
        $id = count($key_columns) === 1
            ? $row->{$key_columns[0]}
            : array_map(static fn (string $key): mixed => $row->{$key}, $key_columns);

        return [
            'id' => $id,
            'updated_at' => $this->formatFreshnessUpdatedAt(
                is_string($updated_at_column) && $updated_at_column !== ''
                    ? ($row->{$updated_at_column} ?? null)
                    : null,
            ),
        ];
    }

    private function formatFreshnessUpdatedAt(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            // toBase() returns MySQL "Y-m-d H:i:s" (app TZ). Normalize to ISO-8601 UTC
            // so clients can compare with Eloquent JSON timestamps without false positives.
            return Date::parse($value)->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<int|string>
     */
    private function normalizeFreshnessCheckIds(ListRequestData $requestData): array
    {
        $raw = $requestData->request->input('check_ids', []);

        if (! is_array($raw)) {
            return [];
        }

        $ids = [];

        foreach ($raw as $value) {
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            if (is_int($value) || is_string($value)) {
                $ids[] = $value;
            } elseif (is_numeric($value)) {
                $ids[] = (string) $value;
            }

            if (count($ids) >= 100) {
                break;
            }
        }

        return array_values(array_unique($ids, SORT_REGULAR));
    }

    /**
     * Classify snapshot ids against the filtered set (no page window) and current page items.
     *
     * @param  list<array{id: mixed, updated_at: string|null}>  $items
     * @param  string|array<int, string>  $key_name
     * @param  array<int, string>  $key_columns
     * @param  list<int|string>  $check_ids
     * @return list<array{id: int|string, status: 'on_page'|'off_page'|'gone', updated_at: string|null}>
     */
    private function buildFreshnessPresence(
        Builder $filtered_query,
        array $items,
        string|array $key_name,
        array $key_columns,
        string $table,
        ?string $updated_at_column,
        array $check_ids,
    ): array {
        if ($check_ids === [] || is_array($key_name)) {
            return [];
        }

        $page_ids = [];

        foreach ($items as $item) {
            $page_ids[(string) $item['id']] = true;
        }

        $found_rows = (clone $filtered_query)
            ->whereIn($table . '.' . $key_name, $check_ids)
            ->toBase()
            ->get();

        $found_by_id = [];

        foreach ($found_rows as $row) {
            $mapped = $this->mapFreshnessRow($row, $key_columns, $updated_at_column);
            $found_by_id[(string) $mapped['id']] = $mapped;
        }

        $presence = [];

        foreach ($check_ids as $id) {
            $key = (string) $id;

            if (! isset($found_by_id[$key])) {
                $presence[] = [
                    'id' => $id,
                    'status' => 'gone',
                    'updated_at' => null,
                ];

                continue;
            }

            $presence[] = [
                'id' => $found_by_id[$key]['id'],
                'status' => isset($page_ids[$key]) ? 'on_page' : 'off_page',
                'updated_at' => $found_by_id[$key]['updated_at'],
            ];
        }

        return $presence;
    }

    private function assertCrudWriteAllowed(Model $model, string $operation): void
    {
        if ($model instanceof RestrictsCrudWrites && in_array($operation, $model->deniedCrudWrites(), true)) {
            throw CrudWriteNotAllowedException::for($model, $operation);
        }
    }

    private function useRecursiveRelationships(Model $model): bool
    {
        return class_uses_trait($model, HasClosureTable::class);
    }

    private function useHasApproval(Model $model): bool
    {
        return class_uses_trait($model, HasApprovals::class);
    }

    private function hasHistory(Model $model): bool
    {
        return class_uses_trait($model, HasVersions::class);
    }

    /**
     * Null only on a vote that names its modifications instead of a record (a pending create).
     *
     * @return array<string, mixed>|string|int|null
     */
    private function getModelKeyValue(ModifyRequestData $filters): array|string|int|null
    {
        /** @var string|array<int,string> $key */
        $key = $this->getModelPrimaryKeyName($filters->model);

        if (is_string($key)) {
            return $filters->{$key};
        }

        $key_value = array_flip($key);

        foreach ($key as $k) {
            $key_value[$k] = $filters->{$k};
        }

        return $key_value;
    }

    /**
     * The key of the record the request names. Every request but a vote names one (the request rules require it),
     * so a missing key is refused instead of reaching the query as no condition.
     *
     * @return array<string, mixed>|string|int
     */
    private function requiredModelKeyValue(ModifyRequestData $filters): array|string|int
    {
        $key_value = $this->getModelKeyValue($filters);

        throw_if($key_value === null, InvalidArgumentException::class, 'A record id is required.');

        return $key_value;
    }

    /**
     * Normalize key value to an array suitable for Builder::where() (column => value or [col => val, ...]).
     *
     * @param  array<string, mixed>|string|int  $keyValue
     * @return array<string, mixed>
     */
    private function keyValueToWhereCondition(Model $model, array|string|int $keyValue): array
    {
        return is_array($keyValue) ? $keyValue : [$model->getKeyName() => $keyValue];
    }

    /**
     * Filter discarded-value messages so that request-metadata keys (filters, primary key) are not reported as errors.
     *
     * @param  array<int, string>  $discardedMessages
     */
    private function filterExpectedDiscardedForError(array $discardedMessages, ModifyRequestData $requestData): ?string
    {
        $pk_keys = is_array($requestData->primaryKey) ? $requestData->primaryKey : [$requestData->primaryKey];
        $expected = array_merge(['filters'], $pk_keys);
        $unexpected = array_filter($discardedMessages, static fn (string $msg): bool => array_all($expected, fn (string|int $key): bool => ! str_contains($msg, "'{$key}'")));

        return $unexpected === [] ? null : implode(', ', $unexpected);
    }

    /**
     * The search of an extender, run on the index of its host (spec
     * `docs/superpowers/specs/2026-11-17-extended-entity-search-design.md`, XS1): the extender has no index of its
     * own, its text is its host row's. It is read with its own permission and ACL (XS2): the request filters and the
     * ACL are translated to the host index ({@see ExtenderFilterTranslator}, XS10), the engine keeps the rows of the
     * extender's alias in place of the host's exclusion of extended rows, and the hits reload as extenders under the
     * extender's whole ACL, in the order of the engine.
     */
    private function searchExtender(SearchRequestData $requestData, Model&IExtendsModel $extender): CrudResult
    {
        $host = ExtenderFilterTranslator::host($extender);

        if (! class_uses_trait($host, Searchable::class)) {
            return new CrudResult(
                data: null,
                error: 'Full-search operation can be done only on Searchable entities',
                statusCode: Response::HTTP_BAD_REQUEST,
            );
        }

        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $extender->getTable(),
            'select',
            $extender->getConnectionName(),
        );

        $this->authorizeRequestedRelations($requestData, lenient_filters: true);

        try {
            $search = app(ExtenderFilterTranslator::class)->search(
                $extender,
                $requestData->filters,
                $this->auth->resolvedAclFilters($permission_name, $extender),
                $requestData->sort,
            );
        } catch (InvalidArgumentException $exception) {
            return $this->invalidSearchConstraintsResult($exception->getMessage());
        }

        return match ($requestData->mode) {
            SearchMode::Orchestrated => $this->searchWithAdvanced($requestData, $permission_name, $search),
            SearchMode::Auto => ($this->advanced_search ?? app(AdvancedSearchService::class))->available($host)
                ? $this->searchWithAdvanced($requestData, $permission_name, $search)
                : $this->searchWithScout($requestData, $permission_name, $search),
            SearchMode::Basic => $this->searchWithScout($requestData, $permission_name, $search),
        };
    }

    /**
     * @param  ExtenderSearch|null  $extender  An extender searched through the index of its host: the engine runs on
     *                                         the host with the translated filters and sort, the hits reload as
     *                                         extenders ({@see self::searchExtender()})
     */
    private function searchWithScout(SearchRequestData $requestData, string $permissionName, ?ExtenderSearch $extender = null, ?ReadableExtenders $readable = null): CrudResult
    {
        $model = $requestData->model;
        $engine_model = $extender !== null ? $extender->host : $model;

        if (is_array($engine_model->getKeyName())) {
            return new CrudResult(
                data: null,
                error: 'Full-search operation does not support composite primary keys yet.',
                statusCode: Response::HTTP_BAD_REQUEST,
            );
        }

        /** @var class-string<Model> $model_class */
        $model_class = $engine_model::class;
        $builder = $model_class::search($requestData->qs);

        // An extender's alias condition replaces the host's exclusion of extended rows: it is in its engine filters.
        foreach (DefaultSearchFilters::of($engine_model, ! $extender instanceof ExtenderSearch && ! $readable instanceof ReadableExtenders) as $field => $value) {
            $builder->where($field, $value);
        }

        // The orchestrated path restricts every strategy to the requested language: the basic one does the same.
        RequestedLocale::apply($builder, $engine_model);

        $request_filters = $requestData->filters;

        if ($extender instanceof ExtenderSearch) {
            $engine_filters = $extender->engineFilters();
            $engine_sort = $extender->sort;
        } else {
            $this->auth->injectAclFilters($requestData, $permissionName);
            $engine_filters = $readable instanceof ReadableExtenders
                ? new FiltersGroup(array_filter([$readable->hostRows(app(ExtenderFilterTranslator::class)), $requestData->filters]), WhereClause::And)
                : $requestData->filters;
            $engine_sort = $requestData->sort;
        }

        try {
            $this->searchConstraintApplier()->apply($builder, $engine_model, $engine_filters, $engine_sort);
        } catch (InvalidArgumentException $exception) {
            return $this->invalidSearchConstraintsResult($exception->getMessage());
        }

        // Only the keys and the total of what the engine reads leave this closure: the hits are read again below,
        // with the relations the caller may read.
        [$ids, $total_records] = RetrievedSelectGuard::forSearchedRows($model_class, static function () use ($builder, $requestData): array {
            if ($requestData->page !== null) {
                $paginator = $builder->paginate($requestData->pagination, 'page', $requestData->page);
                $search_results = $paginator->getCollection();
                $total_records = $paginator->total();
            } else {
                $search_results = $builder->take($requestData->limit)->get();
                $total_records = $search_results->count();
            }

            $ids = $search_results
                ->map(static fn (Model $record): mixed => $record->getKey())
                ->filter(static fn (mixed $key): bool => $key !== null && $key !== '')
                ->values();

            return [$ids, $total_records];
        });

        if ($ids->isEmpty()) {
            return new CrudResult(
                data: new Collection(),
                meta: $this->buildSearchMeta($requestData, 0, 0),
            );
        }

        $hit_key = $extender?->hitKeyColumn();
        $query = $this->searchHitsQuery($model, $ids->all(), $permissionName, $request_filters, $requestData, $hit_key, $readable);
        $this->query_builder->applyRequestedRelations($query, $requestData, $this->relationAuthorizer());

        $records = $query->get();

        $records_by_key = $records->keyBy(static fn (Model $record): string => (string) ($hit_key !== null ? $record->getAttribute($hit_key) : $record->getKey()));
        $records = new Collection(
            $ids
                ->map(static fn (mixed $id): ?Model => $records_by_key->get((string) $id))
                ->filter()
                ->values()
                ->all(),
        );

        $this->applyComputedMethods($records, $requestData);

        if ($readable instanceof ReadableExtenders) {
            $records = $this->upcastExtendedRows($readable, $records);
        }

        $data = $requestData->group_by !== []
            ? $this->applyGroupBy($records, $requestData->group_by)
            : $records;

        $current_records = $data->count();

        return new CrudResult(
            data: $data,
            meta: $this->buildSearchMeta($requestData, $total_records, $current_records),
        );
    }

    /**
     * @param  ExtenderSearch|null  $extender  An extender searched through the index of its host
     *                                         ({@see self::searchExtender()})
     */
    private function searchWithAdvanced(SearchRequestData $requestData, string $permissionName, ?ExtenderSearch $extender = null, ?ReadableExtenders $readable = null): CrudResult
    {
        $advanced_search = $this->advanced_search ?? app(AdvancedSearchService::class);
        $engine_model = $extender !== null ? $extender->host : $requestData->model;

        if (! $advanced_search->available($engine_model)) {
            return new CrudResult(
                data: null,
                error: 'Orchestrated search pipeline is not available for the configured search driver.',
                statusCode: Response::HTTP_NOT_IMPLEMENTED,
            );
        }

        if ($requestData->group_by !== []) {
            return $this->invalidSearchConstraintsResult('Orchestrated search does not support CRUD group_by yet.');
        }

        $request_filters = $requestData->filters;

        if ($extender instanceof ExtenderSearch) {
            $engine_filters = $extender->filters;
            $engine_sort = $extender->sort;
        } else {
            $this->auth->injectAclFilters($requestData, $permissionName);
            $engine_filters = $requestData->filters;
            $engine_sort = $requestData->sort;
        }

        $cost_guard = app(SearchCostGuard::class);
        $withheld_reason = $requestData->cost === SearchDepth::Deep && ! $cost_guard->allowsDeep($this->searchPersonKey($requestData))
            ? SearchCostGuard::RATE_LIMITED
            : null;

        try {
            // As in searchWithScout(): the hits are read again by key, and the engine's own rows go no further.
            $result = RetrievedSelectGuard::forSearchedRows($engine_model::class, static fn (): AdvancedSearchResult => $advanced_search->search(
                $engine_model,
                $requestData->qs,
                $requestData->page ?? 1,
                max(1, $requestData->page !== null ? $requestData->pagination : $requestData->limit),
                $engine_filters,
                $engine_sort,
                $requestData->matching,
                $requestData->matching_options,
                $requestData->cost,
                $cost_guard->clampRetries($requestData->retry),
                $withheld_reason,
                $extender?->hostRows() ?? $readable?->hostRows(app(ExtenderFilterTranslator::class)),
            ));
        } catch (InvalidArgumentException $exception) {
            return $this->invalidSearchConstraintsResult($exception->getMessage());
        }

        return $this->searchResultFromAdvancedResult($requestData, $result, $permissionName, $request_filters, $extender?->hitKeyColumn(), $readable);
    }

    /**
     * Who a deep search is counted against: the signed-in person, else the address the request came from.
     */
    private function searchPersonKey(SearchRequestData $requestData): string
    {
        $user = $requestData->request->user();

        $identifier = $user?->getAuthIdentifier();

        return is_scalar($identifier) ? 'user:' . $identifier : 'ip:' . $requestData->request->ip();
    }

    /**
     * @param  FiltersGroup|null  $requestFilters  The filters of the request, without the ACL filters merged in
     * @param  string|null  $hitKeyColumn  The column the hit keys are matched on; the primary key when null
     * @param  ReadableExtenders|null  $readable  The extenders a host list opened with `with_extended` includes
     */
    private function searchResultFromAdvancedResult(SearchRequestData $requestData, AdvancedSearchResult $result, string $permissionName, ?FiltersGroup $requestFilters = null, ?string $hitKeyColumn = null, ?ReadableExtenders $readable = null): CrudResult
    {
        $model = $requestData->model;
        $ids = $result->ids();

        if ($ids === []) {
            return new CrudResult(
                data: new Collection(),
                meta: $this->buildAdvancedSearchMeta($requestData, $result, 0),
            );
        }

        $query = $this->searchHitsQuery($model, $ids, $permissionName, $requestFilters, $requestData, $hitKeyColumn, $readable);
        $this->query_builder->applyRequestedRelations($query, $requestData, $this->relationAuthorizer());

        $records = $query->get();
        $records_by_key = $records->keyBy(static function (Model $record) use ($hitKeyColumn): string {
            $key = $hitKeyColumn !== null ? $record->getAttribute($hitKeyColumn) : $record->getKey();

            return is_scalar($key) ? (string) $key : '';
        });
        $data = new Collection(
            collect($ids)
                ->map(static fn (string $id): ?Model => $records_by_key->get($id))
                ->filter()
                ->values()
                ->all(),
        );

        $this->applyComputedMethods($data, $requestData);

        if ($readable instanceof ReadableExtenders) {
            $data = $this->upcastExtendedRows($readable, $data);
        }

        return new CrudResult(
            data: $data,
            meta: $this->buildAdvancedSearchMeta($requestData, $result, $data->count()),
        );
    }

    /**
     * The records behind the hits of a search, reloaded by key and authorized again.
     *
     * The ACL row filters of the user reach the engine as filters, but they are not the only barrier: a
     * strategy that dropped them (the text half of a hybrid search once did), or an index that is out of
     * date, would otherwise let a hit through that the user may not see, since only a model that implements
     * {@see IAuthorizesSearchRehydration} checked it again. The same filters are applied to this database
     * query, which is the semantics they have everywhere else in the CRUD service, and the model's own
     * rehydration guard comes on top.
     *
     * The filters of the request are applied by the engine, except the nodes no engine takes (a scope, which
     * only the database can run, and the OR group holding it): that part is applied here, so a request scope
     * narrows the hits as it narrows a list. The ACL filters need no such part: they are applied here whole.
     *
     * The hits of an extender searched through the index of its host carry the keys of the host rows: they are
     * matched on the extender's host key column, and the ACL is the extender's, applied whole here, including the
     * conditions its translation to the host index left out (XS10).
     *
     * The hits of a host list opened with `with_extended` reload with the extended rows of the readable aliases,
     * each passing the ACL of its own entity on top of the host's (XS5).
     *
     * @param  array<int, mixed>  $ids
     * @param  FiltersGroup|null  $requestFilters  The filters of the request, without the ACL filters merged in
     * @param  string|null  $hitKeyColumn  The column the hit keys are matched on; the primary key when null
     * @param  ReadableExtenders|null  $readable  The extenders a host list opened with `with_extended` includes
     * @return Builder<Model>
     */
    private function searchHitsQuery(Model $model, array $ids, string $permissionName, ?FiltersGroup $requestFilters = null, ?SearchRequestData $requestData = null, ?string $hitKeyColumn = null, ?ReadableExtenders $readable = null): Builder
    {
        $query = $hitKeyColumn !== null
            ? $model->newQuery()->whereIn($model->qualifyColumn($hitKeyColumn), $ids)
            : $model->newQuery()->whereKey($ids);

        if ($readable instanceof ReadableExtenders && $requestData instanceof SearchRequestData) {
            $readable->constrain($query, $this->extenderAclApplier($requestData));
        }

        $this->applyHitsAcl($query, $permissionName, $requestData);

        $database_only = $requestFilters instanceof FiltersGroup ? ScoutSearchConstraintApplier::databaseOnlyPart($requestFilters) : null;

        // applyFilters() joins the group as one nested condition, so an OR group never widens the key and ACL conditions.
        if ($database_only instanceof FiltersGroup) {
            $relation_columns = [];
            $this->query_builder->applyFilters($query, $database_only, $relation_columns, $this->relationAuthorizer(), $requestData?->request);
        }

        if ($model instanceof IAuthorizesSearchRehydration) {
            $query = $model->authorizeSearchRehydration($query);
        }

        return $query;
    }

    /**
     * The ACL row filters of the user on the reloaded hits. A model that mounts the attributes of a related record
     * ({@see IMountsRelatedAttributes}) has them applied the way a list applies them, by the CRUD query builder,
     * which resolves a mounted attribute on the relation: the ACL of an extender names the attributes of its host
     * row (a product's `valid_from`), which are no columns of its table.
     *
     * @param  Builder<Model>  $query
     */
    private function applyHitsAcl(Builder $query, string $permissionName, ?SearchRequestData $requestData): void
    {
        $model = $query->getModel();

        if (! $model instanceof IMountsRelatedAttributes) {
            $this->auth->applyAclFiltersToQuery($query, $permissionName);

            return;
        }

        $acl_filters = $this->auth->resolvedAclFilters($permissionName, $model);

        if ($acl_filters instanceof FiltersGroup) {
            $relation_columns = [];
            $this->query_builder->applyFilters($query, $acl_filters, $relation_columns, $this->relationAuthorizer(), $requestData?->request);
        }
    }

    /**
     * The extenders a list of a host includes with `with_extended` (spec
     * `docs/superpowers/specs/2026-11-17-extended-entity-search-design.md`, XS3 to XS5): those whose table the user
     * may `select`, each with the user's ACL on it. Null when the flag is off, when the model is not a host (XS12),
     * or when the user may read no extender: the list is then the host's plain rows, as without the flag.
     */
    private function readableExtenders(ListRequestData $requestData): ?ReadableExtenders
    {
        $host = $requestData->model;

        if (! $requestData->with_extended || ! $host instanceof IExtendableModel) {
            return null;
        }

        $readable = [];

        foreach ($host->extenders() as $alias => $class) {
            /** @var Model&IExtendsModel $extender */
            $extender = new $class();

            if (! $this->auth->checkPermission($requestData->request, $extender->getTable(), 'select', $extender->getConnectionName())) {
                continue;
            }

            $permission_name = $this->auth->buildPermissionName($extender->getTable(), 'select', $extender->getConnectionName());
            $readable[$alias] = ['extender' => $extender, 'acl' => $this->auth->resolvedAclFilters($permission_name, $extender)];
        }

        return $readable === [] ? null : new ReadableExtenders($host, $readable);
    }

    /**
     * Applies an extender's ACL to a query of the extender the way a list applies it, by the CRUD query builder,
     * which resolves the attributes the extender mounts from its host.
     *
     * @return Closure(Builder<Model>, FiltersGroup): void
     */
    private function extenderAclApplier(ListRequestData $requestData): Closure
    {
        return function (Builder $query, FiltersGroup $acl) use ($requestData): void {
            $relation_columns = [];
            $this->query_builder->applyFilters($query, $acl, $relation_columns, $this->relationAuthorizer(), $requestData->request);
        };
    }

    /**
     * The rows of a host list with each extended row replaced by its extender (XS6). The extenders are read under
     * the permission already checked for their table, so the per-row select check is suppressed for them, as for the
     * host.
     *
     * @param  Collection<int, Model>  $rows
     * @return Collection<int, Model>
     */
    private function upcastExtendedRows(ReadableExtenders $readable, Collection $rows): Collection
    {
        return self::withoutSelectGuards(
            $readable->extenderClasses(),
            static fn (): Collection => new Collection($readable->host->upcastExtensions($rows)->all()),
        );
    }

    private function searchConstraintApplier(): ScoutSearchConstraintApplier
    {
        return $this->search_constraint_applier ?? app(ScoutSearchConstraintApplier::class);
    }

    private function invalidSearchConstraintsResult(string $message): CrudResult
    {
        return new CrudResult(
            data: null,
            error: $message,
            statusCode: Response::HTTP_BAD_REQUEST,
        );
    }

    private function buildSearchMeta(SearchRequestData $requestData, int $totalRecords, int $currentRecords): CrudMeta
    {
        $model = $requestData->model;

        return new CrudMeta(
            totalRecords: $totalRecords,
            currentRecords: $currentRecords,
            currentPage: $requestData->page,
            totalPages: $requestData->page !== null ? $requestData->calculateTotalPages($totalRecords) : null,
            pagination: $requestData->pagination,
            from: $requestData->from,
            to: $requestData->to,
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
        );
    }

    private function buildAdvancedSearchMeta(SearchRequestData $requestData, AdvancedSearchResult $result, int $currentRecords): CrudMeta
    {
        $model = $requestData->model;

        return new CrudMeta(
            totalRecords: $result->total,
            currentRecords: $currentRecords,
            currentPage: $result->page,
            totalPages: $result->totalPages,
            pagination: $result->perPage,
            from: $requestData->from,
            to: $requestData->to,
            class: $model::class,
            table: $model->getTable(),
            cachedAt: Date::now(),
            search: $result->meta,
        );
    }

    private function doApproveOperation(ModifyRequestData $requestData, string $operation): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, $operation);
        $permission_name = $this->auth->ensurePermission($requestData->request, $model->getTable(), 'approve', $model->getConnectionName());

        $requested = $requestData->changes['modification'] ?? null;
        $reason = $requestData->changes['reason'] ?? null;
        $vote_reason = is_string($reason) ? $reason : null;

        // A pending create has no record yet: it is named by its modification alone.
        $key_value = $this->getModelKeyValue($requestData);
        $has_record_key = is_array($key_value)
            ? array_filter($key_value, static fn (mixed $value): bool => $value !== null && $value !== '') !== []
            : $key_value !== null && $key_value !== '';
        throw_if(! $has_record_key && ! is_array($requested), InvalidArgumentException::class, 'A record id or the modifications to vote on are required.');

        $found_record = $has_record_key && $key_value !== null
            ? $this->aclFiltered(
                $this->newQueryWithTrashed($model)->where($this->keyValueToWhereCondition($model, $key_value)),
                $permission_name,
            )->firstOrFail()
            : null;

        $user = Auth::user();
        throw_unless($user instanceof User, LogicException::class, 'Authenticated user is required.');
        $connection = ($found_record ?? $model)->getConnection();
        $modification_prototype = (new Modification())->setConnection($connection->getName());

        $connection->transaction(function () use ($model, $found_record, $user, $operation, $modification_prototype, $requested, $vote_reason): void {
            $modifications = $modification_prototype->newQuery()
                ->where('modifiable_type', ($found_record ?? $model)::class)
                ->when(
                    $found_record instanceof Model,
                    static fn (Builder $query): Builder => $query->where('modifiable_id', $found_record?->getKey()),
                    static fn (Builder $query): Builder => $query->whereNull('modifiable_id'),
                );

            if (is_array($requested)) {
                // Only the named requests, and every one of them must belong to this record.
                $modifications = $modifications->whereKey($requested)->lockForUpdate()->get();

                throw_if($modifications->count() !== count($requested), ModelNotFoundException::class, 'No modification found for this record with the given id');
                throw_if($modifications->contains(static fn (Modification $modification): bool => ! $modification->active), DomainException::class, 'A decided request cannot be voted on.');
            } else {
                $modifications = $modifications->activeOnly()->oldest()->lockForUpdate()->get();

                throw_if($modifications->isEmpty(), LogicException::class, sprintf('No modifications to be %sd', $operation));
            }

            foreach ($modifications as $modification) {
                $this->castApprovalVote($user, $modification, $found_record, $operation, $vote_reason);
            }
        });

        if (! $found_record instanceof Model) {
            return new CrudResult(
                data: ['modifications' => array_values($requested ?? [])],
            );
        }

        $found_record->refresh();

        return new CrudResult(
            data: $found_record,
        );
    }

    /**
     * One patch on many keys is refused as a whole, before any record is written, only when no key accepts it: a
     * patch the model refuses whatever the record (a type, a length, a missing field) is one 422 and writes nothing.
     * A rule that reads the record (a `unique` rule excludes the record from its own check, a value rule reads the
     * type of the record it is written to) can refuse the patch for one key and accept it for another, so it is left
     * to each key and refuses only the keys it collides on. The answer therefore does not depend on the order of the
     * keys.
     *
     * @throws ValidationException
     */
    private function assertSharedPatchValid(ManyRecordsData $requestData): void
    {
        if (! $requestData->sharedPatch || $requestData->records === [] || ! in_array($requestData->verb, ['insert', 'update'], true)) {
            return;
        }

        $refusals = [];

        foreach (array_keys($requestData->records) as $index) {
            try {
                $requestData->forRecord($index);

                return;
            } catch (ValidationException $exception) {
                $only_unique = collect($exception->validator->failed())
                    ->flatMap(static fn (array $rules): array => array_keys($rules))
                    ->every(static fn (string $rule): bool => $rule === 'Unique');

                if ($only_unique) {
                    return;
                }

                $refusals[] = $exception;
            }
        }

        // Every key refused it, and the list is never empty here: the patch is what is wrong.
        throw $refusals[0];
    }

    /**
     * The outcome of the record at this position of a write over many records.
     */
    private function manyOutcomeOf(ManyRecordsData $requestData, int $index): BulkOutcome
    {
        $id = $this->manyKeyOf($requestData, $index);

        try {
            $result = $requestData->model->getConnection()->transaction(function () use ($requestData, $index): CrudResult {
                $single = $requestData->forRecord($index);

                return match ($requestData->verb) {
                    'insert' => $this->insert($single),
                    'update' => $this->update($single),
                    'delete' => $this->delete($single),
                    'activate' => $this->activate($single),
                    'inactivate' => $this->inactivate($single),
                    'lock' => $this->lock($single),
                    default => $this->unlock($single),
                };
            });
        } catch (Throwable $exception) {
            $outcome = BulkRefusal::outcomeFor($id, $exception, $index);

            if (! $outcome instanceof BulkOutcome) {
                // A fault of the server, not a decision about this record: kept out of the answer's detail.
                report($exception);

                return new BulkOutcome($id, BulkOutcomeStatus::Refused, 'The operation could not be completed.', $index);
            }

            return $outcome;
        }

        if ($result->statusCode === Response::HTTP_ACCEPTED) {
            return new BulkOutcome($id, BulkOutcomeStatus::Captured, index: $index);
        }

        if ($requestData->verb === 'insert') {
            $created_key = $result->data instanceof Model ? $result->data->getKey() : null;

            return new BulkOutcome(is_int($created_key) || is_string($created_key) ? $created_key : $id, BulkOutcomeStatus::Applied, index: $index);
        }

        // An update that found nothing returns no record, and a delete that found nothing deleted none: on a key that
        // is not called `id` the single write answers 200 for them, where the answer must not say applied.
        $found_nothing = match ($requestData->verb) {
            'update' => $result->data instanceof Collection && $result->data->isEmpty(),
            'delete' => is_array($result->data) && ($result->data['deleted'] ?? null) === 0,
            default => false,
        };

        return new BulkOutcome($id, $found_nothing ? BulkOutcomeStatus::NotFound : BulkOutcomeStatus::Applied, index: $index);
    }

    /**
     * The key a record of a write over many records names: its one key column, or its key columns joined by a comma;
     * null for a record that names none (a creation).
     */
    private function manyKeyOf(ManyRecordsData $requestData, int $index): int|string|null
    {
        $record = $requestData->records[$index];
        $key = $requestData->primaryKey;

        // The write ignores the key an insert on an incrementing model carries: a creation has none until it is made.
        if ($requestData->verb === 'insert' && $requestData->model->incrementing) {
            return null;
        }

        if (! is_array($key)) {
            $value = $record[$key] ?? null;

            return is_int($value) || is_string($value) ? $value : null;
        }

        $values = array_filter(array_map(static fn (string $column): mixed => $record[$column] ?? null, $key), is_scalar(...));

        return $values === [] ? null : implode(',', $values);
    }

    private function pendingRequestOf(Model $record): ?Modification
    {
        return method_exists($record, 'pendingModification') ? $record->pendingModification() : null;
    }

    /**
     * A write sent for approval answers 202 with the request. A single-record write carries the
     * request itself; a multi-record one lists the requests next to what was applied directly.
     *
     * @param  non-empty-list<Modification>  $captured
     */
    private function capturedResult(array $captured, mixed $applied = null, ?string $error = null): CrudResult
    {
        $requests = array_map(
            static fn (Modification $modification): array => ['modification' => $modification->getKey(), 'operation' => $modification->operation->value],
            $captured,
        );

        return new CrudResult(
            data: $applied === null && count($requests) === 1 ? $requests[0] : ['modifications' => $requests, 'applied' => $applied],
            error: $error,
            statusCode: Response::HTTP_ACCEPTED,
        );
    }

    /**
     * @param  "approve"|"disapprove"  $operation
     */
    private function castApprovalVote(User $user, Modification $modification, ?Model $modifiable, string $operation, ?string $reason): void
    {
        resolve(ModificationVoteService::class)->cast($user, $modification, $operation === 'approve', $reason, $modifiable);
    }

    /**
     * One verb, three deliberately different acts.
     *
     * A **lease** is what the edit form takes: an owned, expiring lock that says "I am working on
     * this". It needs no permission of its own beyond `update`, the same right the form already
     * required, and it is what every caller gets unless it asks for something else. A **hold** is an
     * owned lock with no deadline, and a **freeze** is an ownerless one that blocks everybody;
     * both are deliberate administrative acts and both need `lock`.
     *
     * Nothing here is a heartbeat. The client re-calls this operation and reads the answer: an
     * unchanged `affected_records` means the lock it holds is still its own and still valid, and in
     * that case not a single column is written.
     *
     * @param  "lock"|"unlock"  $operation
     */
    private function doLockOperation(ModifyRequestData $requestData, string $operation): CrudResult
    {
        $model = $requestData->model;
        $this->assertCrudWriteAllowed($model, $operation);

        // Through Locked, not the trait alone: a table whose `lock_{table}` setting is
        // off is a table without locks, and asking to take one on it is the same
        // mistake as asking on a model that never had them.
        throw_unless(new Locked()->usesHasLocks($model), BadMethodCallException::class, $model::class . " doesn't support locks");

        $request = $requestData->request;
        $is_single = $request->has('id');
        $intent = $operation === 'lock' ? $this->resolveLockIntent($requestData) : null;

        $key_value = $this->requiredModelKeyValue($requestData);
        $query = $model->newQuery()->where($this->keyValueToWhereCondition($model, $key_value));

        if ($intent instanceof LockIntent) {
            $this->aclFiltered($query, $intent->permission_name);
        }

        $found_records = $query->lazy(100);
        $found_count = 0;
        $affected_records = new Collection();

        $model->getConnection()->transaction(function () use ($found_records, $affected_records, $intent, $operation, $requestData, $is_single, &$found_count): void {
            foreach ($found_records as $found_record) {
                $found_count++;

                // A record that asks more than the permission of its table: refused alone, left as it is among others.
                if (! resolve(PrivilegeGuard::class)->allows($found_record, $operation)) {
                    throw_if($is_single, AuthorizationException::class, 'User cannot ' . $operation . ' ' . $found_record->getTable());

                    continue;
                }

                $changed = $intent instanceof LockIntent
                    ? $this->applyLock($found_record, $intent, $is_single)
                    : $this->applyUnlock($found_record, $requestData, $is_single);

                if ($changed) {
                    $fresh = $found_record->fresh();

                    if ($fresh instanceof Model) {
                        $affected_records->add($fresh);
                    }
                }
            }
        });
        throw_if($found_count === 0, ModelNotFoundException::class, 'No model Found');

        return new CrudResult(
            data: $affected_records,
        );
    }

    /**
     * Reads what the caller is asking for, and authorizes it.
     *
     * The permission is chosen by the shape of the lock being asked for, not by who is asking: a
     * user who happens to hold `lock` still only takes a lease when it opens an edit form, because
     * the form does not ask to freeze anything.
     */
    private function resolveLockIntent(ModifyRequestData $requestData): LockIntent
    {
        $model = $requestData->model;
        $request = $requestData->request;
        $table = $model->getTable();
        $connection = $model->getConnectionName();

        $until_is_explicit = $request->has('locked_until');
        $until = $until_is_explicit ? $this->parseLockDeadline($request->input('locked_until')) : null;

        if ($request->boolean('freeze')) {
            $permission_name = $this->auth->ensurePermission($request, $table, 'lock', $connection);

            return new LockIntent(
                freeze: true,
                user_id: null,
                until: $until,
                until_is_explicit: true,
                permission_name: $permission_name,
            );
        }

        $user = Auth::user();

        // Without an owner the write would produce a freeze, so an anonymous caller asking for a
        // lease would silently block the record for everyone. Refuse rather than degrade.
        throw_unless(
            $user instanceof Authenticatable,
            AuthorizationException::class,
            'An anonymous caller cannot take a lock: a lock with no owner blocks the record for everybody.',
        );

        $permission_name = $this->auth->ensurePermission($request, $table, 'update', $connection);

        if (! $until_is_explicit) {
            $until = now()->addSeconds(new Locked()->leaseTtl());
        } elseif (! $until instanceof DateTimeInterface) {
            // An owned lock with no deadline is a hold: it never lapses on its own, so it is an
            // administrative act rather than part of the edit lifecycle.
            $this->auth->ensurePermission($request, $table, 'lock', $connection);
        }

        return new LockIntent(
            freeze: false,
            user_id: (int) $user->getAuthIdentifier(),
            until: $until,
            until_is_explicit: $until_is_explicit,
            permission_name: $permission_name,
        );
    }

    private function parseLockDeadline(mixed $value): ?DateTimeInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        throw_unless(is_string($value) || is_numeric($value), InvalidArgumentException::class, 'locked_until must be a date.');

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new InvalidArgumentException('locked_until is not a valid date.');
        }
    }

    /**
     * @return bool whether anything was written
     */
    private function applyLock(ILockableModel&Model $record, LockIntent $intent, bool $is_single): bool
    {
        $locked = new Locked();
        $owner = $record->getAttribute($locked->lockedByColumn());
        $owner_id = $owner === null ? null : (int) $owner;

        if (! $record->isLocked()) {
            $record->lock($intent->freeze ? null : $this->lockOwner($intent), $intent->until);

            return true;
        }

        $held_by_caller = $owner_id !== null && $owner_id === $intent->user_id;
        $frozen = $owner_id === null;

        if ($intent->freeze && $frozen) {
            return $this->moveDeadline($record, $intent, $locked);
        }

        if (! $held_by_caller) {
            // Somebody else's lease, or a freeze. Reporting it is only useful when the caller named
            // a single record; a bulk call skips what it may not touch and says so by omission.
            throw_if($is_single, LockedModelException::class, $this->lockConflictMessage($record, $locked));

            return false;
        }

        if ($intent->freeze) {
            // The caller is turning its own lease into a freeze: a different lock, so it starts now.
            $record->lock(null, $intent->until);

            return true;
        }

        return $this->moveDeadline($record, $intent, $locked);
    }

    /**
     * Applies the deadline of an intent to a lock the caller already holds.
     *
     * The lease deadline is fixed when the lock is taken, not rolling. This method is only reached
     * when the caller's own lock is still valid, so an implicit refresh has nothing to do: writing
     * the configured TTL again would rewrite the row on every poll, would move a deadline the user
     * never asked to move, and would silently shorten a lock deliberately held for longer. Doing
     * nothing is what makes the periodic re-lock a pure read.
     *
     * An explicit deadline is different: it is an assignment, and the lock is the caller's own to
     * shorten or extend.
     */
    private function moveDeadline(Model $record, LockIntent $intent, Locked $locked): bool
    {
        if (! $intent->until_is_explicit) {
            return false;
        }

        $current = $record->getAttribute($locked->lockedUntilColumn());
        $current = $current === null ? null : Carbon::parse($current);

        if ($current === null && $intent->until === null) {
            return false;
        }

        if ($current !== null && $intent->until !== null && $current->equalTo($intent->until)) {
            return false;
        }

        $record->setLockDeadline($intent->until);

        return true;
    }

    /**
     * @return bool whether anything was written
     */
    private function applyUnlock(ILockableModel&Model $record, ModifyRequestData $requestData, bool $is_single): bool
    {
        if (! $record->isLocked()) {
            // Already in the target state. Not an error, and not a 304 either: the envelope says so
            // by returning no affected record.
            return false;
        }

        $locked = new Locked();
        $owner = $record->getAttribute($locked->lockedByColumn());
        $user = Auth::user();
        $held_by_caller = $owner !== null
            && $user instanceof Authenticatable
            && (int) $owner === (int) $user->getAuthIdentifier();

        if ($held_by_caller) {
            // Releasing your own lock is the owner's right and needs no permission of its own.
            $record->forceUnlock();

            return true;
        }

        $model = $requestData->model;
        $permission_name = $this->auth->ensurePermission(
            $requestData->request,
            $model->getTable(),
            'unlock',
            $model->getConnectionName(),
        );

        if (! $this->recordMatchesAcl($record, $permission_name)) {
            throw_if($is_single, LockedModelException::class, $this->lockConflictMessage($record, $locked));

            return false;
        }

        $record->forceUnlock();

        return true;
    }

    /**
     * The optimistic version the client claims to be holding, if any.
     *
     * Only honoured when the request names a single record. A version belongs to one row that one
     * client read; applying it to every row a bulk criteria matched would either fail at random or,
     * worse, pass and silently overwrite rows the client never saw.
     */
    private function requestedLockVersion(ModifyRequestData $requestData): ?int
    {
        if (! $requestData->request->has('id')) {
            return null;
        }

        $version = $requestData->changes['lock_version'] ?? $requestData->request->input('lock_version');

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Apply a permission's ACL when the permission exists. The pending-approvals lists read
     * permissions the user need not hold, and a permission nobody defined has no ACL to apply.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function aclFilteredIfDefined(Builder $query, string $permission_name): Builder
    {
        return $this->permissionExists($permission_name) ? $this->aclFiltered($query, $permission_name) : $query;
    }

    private function permissionExists(string $permission_name): bool
    {
        return Permission::query()->where('name', $permission_name)->exists();
    }

    /**
     * Narrows a write query to the rows the caller's ACL actually reaches.
     *
     * The entity-level check says the caller may perform the operation at all; without this, every
     * write path resolved its rows by key alone, so a row-level ACL that hid a record from a list
     * did nothing to stop the same user updating, deleting or approving it by id.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function aclFiltered(Builder $query, string $permission_name): Builder
    {
        $this->auth->applyAclFiltersToQuery($query, $permission_name);

        return $query;
    }

    /**
     * Whether the record is still reachable once the ACL row filters of a permission are applied.
     *
     * The entity-level check says the caller may perform the operation at all; this says whether it
     * may perform it on *this* row.
     */
    private function recordMatchesAcl(Model $record, string $permission_name): bool
    {
        $query = $record->newQueryWithoutScopes()->whereKey($record->getKey());
        $this->auth->applyAclFiltersToQuery($query, $permission_name);

        return $query->exists();
    }

    private function lockOwner(LockIntent $intent): ?Authenticatable
    {
        $user = Auth::user();

        return $intent->freeze ? null : $user;
    }

    private function lockConflictMessage(Model $record, Locked $locked): string
    {
        $owner = $record->getAttribute($locked->lockedByColumn());
        $until = $record->getAttribute($locked->lockedUntilColumn());

        $who = $owner === null
            ? 'The record is frozen'
            : sprintf('The record is locked by user #%s', $owner);

        return $until === null
            ? $who . ' and the lock has no expiry.'
            : sprintf('%s until %s.', $who, Carbon::parse($until)->toIso8601String());
    }

    private function applyComputedMethods(mixed $data, ListRequestData|SelectRequestData $request_data): void
    {
        $methods_by_relation = $this->extractMethodColumns($request_data);

        if ($methods_by_relation === []) {
            return;
        }

        if ($data instanceof Model) {
            $this->applyMethodsToModel($data, $methods_by_relation);

            return;
        }

        if (is_iterable($data)) {
            foreach ($data as $model) {
                if ($model instanceof Model) {
                    $this->applyMethodsToModel($model, $methods_by_relation);
                }
            }
        }
    }

    /**
     * @return array<string,array<int,string>>
     */
    private function extractMethodColumns(SelectRequestData $request_data): array
    {
        $methods_by_relation = [];
        $main_entity = $request_data->model->getTable();

        foreach ($request_data->columns ?? [] as $column) {
            if ($column->type !== ColumnType::Method) {
                continue;
            }

            $index = str_replace($main_entity . '.', '', $column->name);
            $splitted = preg_split('/\.(?=[^.]*$)/', $index, 2);

            if ($splitted === false) {
                continue;
            }

            $relation = $splitted[1] ?? null ? $splitted[0] : '';
            $method = $splitted[1] ?? $splitted[0];

            if (! array_key_exists($relation, $methods_by_relation)) {
                $methods_by_relation[$relation] = [];
            }

            if (! in_array($method, $methods_by_relation[$relation], true)) {
                $methods_by_relation[$relation][] = $method;
            }
        }

        return $methods_by_relation;
    }

    /**
     * @param  array<string,array<int,string>>  $methods_by_relation
     */
    private function applyMethodsToModel(Model $model, array $methods_by_relation): void
    {
        foreach ($methods_by_relation as $relation_path => $methods) {
            if ($relation_path === '') {
                $this->applyMethodsToTarget($model, $methods);

                continue;
            }

            $this->applyMethodsToRelationPath($model, $relation_path, $methods);
        }
    }

    /**
     * @param  array<int,string>  $methods
     */
    private function applyMethodsToTarget(Model $model, array $methods): void
    {
        foreach ($methods as $method) {
            $value = $this->resolveMethodValue($model, $method);
            $model->setAttribute($method, $value);
        }
    }

    /**
     * @param  array<int,string>  $methods
     */
    private function applyMethodsToRelationPath(Model $model, string $relation_path, array $methods): void
    {
        $segments = explode('.', $relation_path);
        $targets = [$model];

        foreach ($segments as $segment) {
            $next_targets = [];

            foreach ($targets as $target) {
                // Only a relation the query loaded: reading an unloaded one by name would make Eloquent call
                // the same-named method, whatever it is.
                if (! $target->relationLoaded($segment)) {
                    continue;
                }

                $related = $target->getRelation($segment);

                if ($related instanceof Model) {
                    $next_targets[] = $related;

                    continue;
                }

                if (is_iterable($related)) {
                    foreach ($related as $item) {
                        if ($item instanceof Model) {
                            $next_targets[] = $item;
                        }
                    }
                }
            }

            if ($next_targets === []) {
                return;
            }

            $targets = $next_targets;
        }

        foreach ($targets as $target) {
            $this->applyMethodsToTarget($target, $methods);
        }
    }

    private function resolveMethodValue(Model $model, string $method): mixed
    {
        throw_unless(method_exists($model, $method), UnexpectedValueException::class, sprintf('Method %s not found on %s', $method, $model::class));

        throw_if($this->methodRequiresParameters($model, $method), UnexpectedValueException::class, sprintf('Method %s requires parameters on %s', $method, $model::class));

        throw_unless(ComputedColumnGuard::isSafeMethod($model, $method), UnexpectedValueException::class, sprintf('Method %s cannot be computed on %s', $method, $model::class));

        return $model->{$method}();
    }

    private function methodRequiresParameters(Model $model, string $method): bool
    {
        return self::$method_requires_parameters_cache[$model::class . '::' . $method]
            ??= (new ReflectionMethod($model, $method))->getNumberOfRequiredParameters() > 0;
    }

    /**
     * @return string|array<int, string>
     */
    private function getModelPrimaryKeyName(Model $model): array|string
    {
        /** @var string|array<int, string> $key */
        return $model->getKeyName();
    }

    /**
     * A query of the main model constrained to the record the request names by its primary key, read from the
     * validated data, the input or the route. A missing key part fails as not found, so the caller answers 404.
     *
     * @param  string  $operation  The operation named in the not-found message.
     * @return Builder<Model>
     */
    private function queryOfRequestedKey(Model $model, Request $request, string $operation): Builder
    {
        $key = $this->getModelPrimaryKeyName($model);
        $key_names = is_array($key) ? $key : [$key];
        $key_values = array_map(fn (string $k): mixed => $this->resolveKeyFromRequest($request, $k), $key_names);

        throw_if(
            array_any($key_values, static fn (mixed $value): bool => $value === null || $value === ''),
            ModelNotFoundException::class,
            sprintf('Primary key is required for %s.', $operation),
        );

        return $model->newQuery()->where(array_combine($key_names, $key_values));
    }

    private function resolveKeyFromRequest(Request $request, string $key): mixed
    {
        if ($request instanceof FormRequest && $this->hasBeenValidated($request)) {
            $validated = $request->validated($key);

            if ($validated !== null && $validated !== '') {
                return $validated;
            }
        }

        return $request->input($key) ?? $request->route($key);
    }

    /**
     * Whether the form request went through validation. A caller that builds one by hand, as the AI
     * assistant's tools do, never runs it, and `validated()` on such a request fails on a null validator.
     */
    private function hasBeenValidated(FormRequest $request): bool
    {
        return (fn (): bool => $this->validator !== null)->call($request);
    }

    /**
     * @return Builder<Model>
     */
    private function newQueryWithTrashed(Model $model): Builder
    {
        $query = $model->newQuery();
        $traits = class_uses_recursive($model::class);

        if (in_array(CoreSoftDeletes::class, $traits, true)) {
            $query->withoutGlobalScope(CustomSoftDeletingScope::class);

            return $query;
        }

        if (in_array(EloquentSoftDeletes::class, $traits, true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $query;
    }
}
