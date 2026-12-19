<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laraplate\Core\Casts\IParsableRequest;
use Laraplate\Core\Casts\ManyRecordsData;
use Laraplate\Core\Casts\ModifyRequestData;
use Laraplate\Core\Models\Concerns\HasValidations;
use Laraplate\Core\Support\BooleanInput;
use Laraplate\Core\Support\CrudReadCaps;
use Override;

// use Illuminate\Foundation\Http\FormRequest;

final class ModifyRequest extends CrudRequest implements IParsableRequest
{
    /**
     * @var array<string, mixed>
     */
    private array $mergeRules = [];

    /**
     * The body of each record when the request names many (a JSON array, or an object whose key is a list); null
     * for the single request of one record.
     *
     * @var list<mixed>|null
     */
    private ?array $manyRecords = null;

    /**
     * Why a body that names many records cannot be read as such, when it cannot.
     */
    private ?string $manyError = null;

    /**
     * Whether the many records are one patch on a list of keys.
     */
    private bool $manyIsPatch = false;

    #[Override]
    public function rules(): array
    {
        return array_merge(parent::rules(), $this->mergeRules);
    }

    /**
     * Whether the request names many records (spec 2026-12-17-crud-write-routes-take-many-records-design.md): known
     * once the request is validated.
     */
    public function isMany(): bool
    {
        return $this->manyRecords !== null;
    }

    public function parsedMany(): ManyRecordsData
    {
        /** @var list<array<string, mixed>> $records */
        $records = $this->manyRecords ?? [];

        /** @phpstan-ignore method.notFound */
        return new ManyRecordsData($this, $this->resolveMainEntity(), $this->safe()->only(['connection']), $this->primaryKey, $this->resolveModule(), $this->manyVerb(), $records, $this->manyIsPatch);
    }

    #[Override]
    public function parsed(): ModifyRequestData
    {
        /** @phpstan-ignore method.notFound */
        return new ModifyRequestData($this, $this->resolveMainEntity(), $this->validated(), $this->primaryKey, $this->input('module'));
    }

    #[Override]
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->manyRecords = $this->readManyRecords();

        if ($this->manyRecords !== null) {
            $this->mergeRules = $this->manyRules();
            $this->merge(['records' => $this->manyRecords]);

            return;
        }

        // Model is resolved by CrudRequest: coerce only known boolean attributes so
        // "true"/"yes" survive Laravel's boolean rule without touching string fields.
        $this->coerceBooleanInputs();

        // Ensure primary key (e.g. id) from route/query is in request for update/delete so validated() and ModifyRequestData have it
        $pk = is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey];

        foreach ($pk as $key) {
            $value = $this->route($key) ?? $this->input($key);

            if ($value !== null && $value !== '') {
                $this->merge([$key => $value]);
            }
        }

        $to_merge = [
            'filters' => $this->filters ?? [],
            // Many-to-many relation sync payload: { relation: [id, ...] }. Kept
            // separate from column changes; the whitelist is enforced in CrudService.
            'relations' => ['sometimes', 'array'],
            'relations.*' => ['array'],
            'relations.*.*' => ['integer'],
            // The membership the form loaded, per relation it syncs: a sync is refused when it changed (D40).
            'expected_relations' => ['sometimes', 'array'],
            'expected_relations.*' => ['array'],
            'expected_relations.*.*' => ['integer'],
        ];

        /** @phpstan-ignore method.notFound */
        $is_insert = Str::contains($this->url(), '/insert/');

        /** @phpstan-ignore method.notFound */
        $is_update = Str::contains($this->url(), '/update/');
        $is_autoincrement = $this->model->incrementing;

        // Primary key: required for update/detail/delete; omit from rules on insert with autoincrement so it is not validated
        if (! $is_autoincrement || ! $is_insert) {
            $validation = ['required'];

            if ($this->model->getKeyType() === 'int') {
                $validation[] = 'integer';
                $validation[] = 'numeric';
            }

            foreach (is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey] as $key) {
                $to_merge[$key] = $validation;
            }
        }

        // if model has built-in validation rules, add them for validation (do not merge into input)
        /** @phpstan-ignore method.notFound */
        $is_delete = Str::contains($this->url(), '/delete/');

        // A withdrawal or a vote names the requests it acts on and writes nothing on the record
        // itself, so the model's own rules do not apply to it.
        /** @phpstan-ignore method.notFound */
        $is_withdraw = Str::contains($this->url(), '/withdraw/');

        /** @phpstan-ignore method.notFound */
        $is_vote = Str::contains($this->url(), ['/approve/', '/disapprove/']);

        if ($is_withdraw) {
            $to_merge['modification'] = ['required', 'integer'];
        }

        if ($is_vote) {
            // A pending create has no record yet, so a vote naming its modifications needs no id.
            foreach (is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey] as $key) {
                if (isset($to_merge[$key])) {
                    $to_merge[$key] = ['required_without:modification', ...array_values(array_diff($to_merge[$key], ['required']))];
                }
            }

            // One request id or a list of them; none votes on every active request of the record.
            if ($this->has('modification') && ! is_array($this->input('modification'))) {
                $this->merge(['modification' => [$this->input('modification')]]);
            }

            $to_merge['modification'] = ['sometimes', 'array', 'min:1'];
            $to_merge['modification.*'] = ['integer', 'distinct'];
            $to_merge['reason'] = ['sometimes', 'nullable', 'string', 'max:255'];
        }

        if (class_uses_trait($this->model, HasValidations::class) && ! $is_delete && ! $is_withdraw && ! $is_vote) {
            /** @phpstan-ignore method.notFound */
            $main_entity = $this->resolveMainEntity();

            $pk_keys = is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey];

            // `$this->model` is a blank instance, resolved from the route only to read its rules. A model's
            // update rules exclude the record from its own unique checks through its key
            // (`unique:table,name,{$this->id}`): without a key that exclusion is empty and saving a record
            // with its current unique value is rejected as already used. Give a copy the key being updated.
            $rules_model = $this->model;

            if ($is_update && ! is_array($this->primaryKey)) {
                $key_value = $this->input($this->primaryKey);

                if ($key_value !== null && $key_value !== '') {
                    $rules_model = clone $this->model;
                    $rules_model->setAttribute($this->primaryKey, $key_value);
                }
            }

            foreach ($rules_model->getOperationRules($is_insert ? 'create' : ($is_update ? 'update' : null)) as $attribute => $rule) {
                $rule_key = $attribute;

                // For update/delete skip merging model rules for primary key so we don't validate "exists" (service returns 404 when not found)
                if (($is_update || $is_delete) && in_array($rule_key, $pk_keys, true)) {
                    continue;
                }
                $existing = $to_merge[$rule_key] ?? [];
                $normalized = $this->normalizeRules($rule);

                // For update/delete, only validate non-PK fields when present (avoid requiring password/username on partial update)
                if (($is_update || $is_delete) && ! in_array($rule_key, $pk_keys, true)) {
                    $normalized = $this->mergeRulesUnique(['sometimes', ...$normalized]);
                }
                $to_merge[$rule_key] = $this->mergeRulesUnique([...(array) $existing, ...$normalized]);

                $to_merge['filters'][] = ['property' => $rule_key, 'value' => $this->input($rule_key) ?? $this->input(sprintf('%s.%s', $main_entity, $rule_key))];
            }
        }

        $this->mergeRules = $to_merge;
        $this->merge(['filters' => $this->filters ?? []]);
    }

    /**
     * The route's verb when it is one that names records, otherwise ''.
     */
    private function manyVerb(): string
    {
        foreach (ManyRecordsData::VERBS as $verb) {
            /** @phpstan-ignore method.notFound */
            if (Str::contains($this->url(), sprintf('/%s/', $verb))) {
                return $verb;
            }
        }

        return '';
    }

    /**
     * One body per record when the body names many: a JSON array of bodies, or an object whose primary key holds a
     * list of keys and whose other fields are the patch each of them receives. Null for a single request.
     *
     * @return list<mixed>|null
     */
    private function readManyRecords(): ?array
    {
        $verb = $this->manyVerb();

        if ($verb === '' || ! $this->model instanceof Model) {
            return null;
        }

        $key = $this->primaryKey;

        if ($this->isJson() && str_starts_with(mb_ltrim($this->getContent()), '[')) {
            $decoded = json_decode($this->getContent(), true);

            // `[]` is what a client that has no fields to send writes for an empty body: the single request of
            // always, which the validation answers with the fields it lacks.
            if (! is_array($decoded) || $decoded === []) {
                return null;
            }

            // The bodies are read from the cleaned JSON bag (trimmed strings, empty strings as null), as a single
            // request reads its own: the listed ones are the numeric keys, the others were merged in by the request.
            $listed = array_values(array_filter($this->json()->all(), static fn (mixed $record, int|string $position): bool => is_int($position), ARRAY_FILTER_USE_BOTH));

            return array_map(fn (mixed $record): mixed => is_array($record) && ! is_array($key) ? $this->withKeyRead($record, $key) : $record, $listed);
        }

        if (is_array($key)) {
            return null;
        }

        $keys = $this->input($key);

        if (! is_array($keys) || ! array_is_list($keys)) {
            return null;
        }

        if ($verb === 'insert') {
            $this->manyError = 'A list of keys names nothing to create: send a list of bodies instead.';
        }

        $this->manyIsPatch = true;
        $patch = array_diff_key($this->getInputSource()->all(), array_flip([$key, 'entity', 'module', 'connection']));

        return array_map(fn (mixed $one): array => [...$patch, $key => $this->keyRead($one)], $keys);
    }

    /**
     * @param  array<array-key, mixed>  $record
     * @return array<array-key, mixed>
     */
    private function withKeyRead(array $record, string $key): array
    {
        if (array_key_exists($key, $record)) {
            $record[$key] = $this->keyRead($record[$key]);
        }

        return $record;
    }

    /**
     * A key as the model keys by: a whole number is read as one whatever its spelling (` 5` and `5` are the same
     * record), and anything else is left for the validation to refuse.
     */
    private function keyRead(mixed $key): mixed
    {
        if (is_string($key)) {
            $key = mb_trim($key);
        }

        if ($this->model?->getKeyType() === 'int' && is_string($key) && preg_match('/^-?\d+$/', $key) === 1) {
            return (int) $key;
        }

        return $key;
    }

    /**
     * The rules of the envelope of a request that names many records: how many, what shape and which keys. What a
     * record may carry is validated by its own single-record request.
     *
     * @return array<string, mixed>
     */
    private function manyRules(): array
    {
        $keys = is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey];
        $key_rules = $this->model?->getKeyType() === 'int' ? ['integer', 'regex:/^-?\d+$/'] : ['string'];
        $needs_key = $this->manyVerb() !== 'insert' || ! $this->model?->incrementing;

        $rules = [
            'records' => [
                'required',
                'array',
                'min:1',
                'max:' . CrudReadCaps::bulkIds(),
                function (string $attribute, mixed $value, Closure $fail) use ($keys): void {
                    if ($this->manyError !== null) {
                        $fail($this->manyError);

                        return;
                    }

                    $seen = [];

                    // An insert on an incrementing model names no record by the key its body carries: the write
                    // ignores it, so two bodies with the same one are not a repeat.
                    if ($this->manyVerb() === 'insert' && $this->model?->incrementing === true) {
                        return;
                    }

                    foreach (is_array($value) ? $value : [] as $record) {
                        $identity = is_array($record) ? array_map(static fn (string $column): mixed => $record[$column] ?? null, $keys) : [];

                        if (is_array($record) && ! in_array(null, $identity, true) && isset($seen[json_encode($identity)])) {
                            $fail('A record is named twice in the same request.');

                            return;
                        }

                        $seen[json_encode($identity)] = true;
                    }
                },
            ],
            // The connection is the request's, named once: a record naming another would leave the permission check
            // and the transaction on the request's connection while its own write ran on the other.
            'records.*.connection' => ['prohibited'],
            'records.*' => [
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && $value !== [] && array_is_list($value)) {
                        $fail('A record is an object of fields, not a list.');
                    }
                },
            ],
        ];

        if ($needs_key) {
            foreach ($keys as $column) {
                $rules['records.*.' . $column] = ['required', ...$key_rules];
            }
        }

        return $rules;
    }

    /**
     * Merge rule arrays and deduplicate only when all elements are scalar (string/int) so that Laravel rule objects (e.g. Password) are preserved.
     *
     * @param  array<int, mixed>  $rules
     * @return array<int, string|object>
     */
    private function mergeRulesUnique(array $rules): array
    {
        $all_scalar = ! array_filter($rules, static fn (mixed $r): bool => ! is_scalar($r));

        return array_values($all_scalar ? array_unique($rules) : $rules);
    }

    /**
     * Normalize rules so that strings containing "|" are split into separate rules (Laravel expects either a single string to split or an array of individual rules).
     *
     * @param  array<int, mixed>|string|mixed  $rule
     * @return array<int, string|object>
     */
    private function normalizeRules(array|string $rule): array
    {
        $rules = is_array($rule) ? $rule : [$rule];
        $result = [];

        foreach ($rules as $r) {
            if (is_string($r) && str_contains($r, '|')) {
                foreach (explode('|', $r) as $part) {
                    $part = mb_trim($part);

                    if ($part !== '') {
                        $result[] = $part;
                    }
                }
            } else {
                $result[] = $r;
            }
        }

        return $result;
    }

    /**
     * Rewrite recognised boolean forms on attributes the model already declares as boolean.
     */
    private function coerceBooleanInputs(): void
    {
        if (! $this->model instanceof Model) {
            return;
        }

        $attributes = BooleanInput::attributeNames($this->model);

        if ($attributes === []) {
            return;
        }

        $main_entity = $this->resolveMainEntity();
        $merge = [];

        foreach ($attributes as $attribute) {
            foreach ([$attribute, $main_entity . '.' . $attribute] as $key) {
                if (! $this->exists($key)) {
                    continue;
                }

                $merge[$key] = BooleanInput::coerce($this->input($key));
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
