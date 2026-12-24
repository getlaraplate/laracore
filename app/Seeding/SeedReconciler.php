<?php

declare(strict_types=1);

namespace Laraplate\Core\Seeding;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Models\Setting;

final class SeedReconciler
{
    /**
     * Align persisted rows with their declared definition.
     *
     * Query budget is fixed: one read, one upsert, one restore, one baseline
     * backfill. Each write runs only when its set is non-empty.
     */
    public function reconcile(SeedDefinition $definition): ReconciliationOutcome
    {
        $column = $definition->identityColumn();
        $model_class = $definition->modelClass;

        /** @var Model $model */
        $model = new $model_class();

        // withTrashed() exists only on a soft-deletable model's builder, and a
        // definition can name any model, so the call is made when the contract says
        // it is there rather than on faith.
        $existing_query = $model_class::query()->withoutGlobalScopes();

        if (is_a($model_class, ISoftDeletableModel::class, true)) {
            /** @var Builder<Model&ISoftDeletableModel> $existing_query */
            $existing_query->withTrashed();
        }

        $existing = $existing_query
            ->whereIn($column, array_column($definition->rows, $column))
            ->get()
            ->keyBy($column);

        $upsert_payload = [];
        $created = [];
        $realigned = [];
        $restored = [];
        $needs_baseline = [];
        $unchanged = 0;

        foreach ($definition->rows as $row) {
            $key = (string) $row[$column];
            $current = $existing->get($key);

            if ($current === null) {
                $created[] = $key;
                $upsert_payload[] = $this->fullPayload($definition, $row, $model);

                continue;
            }

            if ($current instanceof ISoftDeletableModel && $current->trashed()) {
                $restored[] = $key;
            }

            if ($definition->initial !== [] && (
                $current->getAttribute('seeded_value') === null
                || $definition->module !== $current->getAttribute('module')
            )) {
                // Reuse the full row, not a bare {column, module, seeded_value}
                // tuple: upsert() still performs a real INSERT under the hood,
                // and a partial row would trip NOT NULL constraints on columns
                // outside the conflict target. Only seeded_value/module are
                // actually written — see the $update list below.
                //
                // The module check (not just seeded_value IS NULL) matters
                // because module is an ownership stamp, not operator data: a
                // row that already has a baseline must still have its module
                // corrected if the code now attributes it to a different
                // module (e.g. a per-model setting reclassified from Core to
                // the module that actually owns the model). Without this, the
                // stamp freezes at whatever the first reconcile wrote and
                // never repairs itself on existing installations.
                $needs_baseline[] = $this->fullPayload($definition, $row, $model);
            }

            if ($this->structuralDiffers($definition, $current, $row)) {
                $realigned[] = $key;
                $upsert_payload[] = $this->fullPayload($definition, $row, $model);

                continue;
            }

            $unchanged++;
        }

        $connection = $model->getConnection();

        $connection->transaction(function () use (
            $model_class,
            $definition,
            $column,
            $upsert_payload,
            $restored,
            $needs_baseline,
        ): void {
            if ($upsert_payload !== []) {
                // Structural columns only: value, seeded_value and module are
                // written on insert and must never be moved by a realignment.
                $model_class::query()->upsert($upsert_payload, [$column], $definition->structural);
            }

            // A row can only be in $restored when it was found trashed above, which
            // this model must be soft-deletable for, so the guard here is the
            // analyser's rather than a second runtime condition.
            if ($restored !== [] && is_a($model_class, ISoftDeletableModel::class, true)) {
                $model_class::query()
                    ->withoutGlobalScopes()
                    ->withTrashed()
                    ->whereIn($column, $restored)
                    ->restore();
            }

            if ($needs_baseline !== []) {
                $model_class::query()
                    ->upsert($needs_baseline, [$column], ['seeded_value', 'module']);
            }
        });

        return new ReconciliationOutcome($created, $realigned, $restored, $unchanged);
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function fullPayload(SeedDefinition $definition, array $row, Model $model): array
    {
        $payload = $row;
        $payload['module'] = $definition->module;

        foreach ($definition->initial as $field) {
            if (array_key_exists($field, $row)) {
                $payload['seeded_value'] = $row[$field];
            }
        }

        $payload = $this->encodeJsonCasts($model, $payload);

        // A JSON null is a value: core_settings.value is NOT NULL while a command-managed
        // setting may start unset. Other nullable JSON columns keep SQL NULL.
        $casts = $model->getCasts();

        foreach ($definition->initial as $field) {
            if ($field === 'value' && $model instanceof Setting && ($row[$field] ?? null) === null && in_array($casts[$field] ?? null, ['array', 'json', 'object', 'collection'], true)) {
                $payload[$field] = 'null';
            }
        }

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $row
     */
    private function structuralDiffers(SeedDefinition $definition, Model $current, array $row): bool
    {
        foreach ($definition->structural as $field) {
            if (! array_key_exists($field, $row)) {
                continue;
            }

            if (! ValueComparator::equal($current->getAttribute($field), $row[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * upsert() bypasses Eloquent casts entirely, so any column the model casts
     * to an array-like type (json/array/object/collection) must be hand-encoded
     * here or the raw PHP value would reach the database uncoerced. This walks
     * every payload field rather than trusting the definition's own field
     * lists, so a structural json column (e.g. Setting::$choices) is encoded
     * exactly like an initial one.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function encodeJsonCasts(Model $model, array $payload): array
    {
        $casts = $model->getCasts();

        foreach ($payload as $field => $value) {
            if ($value === null || ! isset($casts[$field])) {
                continue;
            }

            if (in_array($casts[$field], ['array', 'json', 'object', 'collection'], true)) {
                $payload[$field] = json_encode($value, JSON_THROW_ON_ERROR);
            }
        }

        return $payload;
    }
}
