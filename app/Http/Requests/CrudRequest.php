<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use function modules;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Laraplate\Core\Casts\CrudRequestData;
use Laraplate\Core\Casts\IParsableRequest;
use Laraplate\Core\Exceptions\EntityNotFoundException;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Services\Crud\CrudEntityGuard;
use Nwidart\Modules\Facades\Module;
use Override;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @property ?string $connection
 *
 * @method mixed route(?string $name = null)
 * @method mixed input(string $name)
 * @method mixed validated(array|string $key = null, $default = null)
 * @method mixed get(string $key, $default = null)
 * @method mixed all(array|string $key = null, $default = null)
 * @method mixed input(string $key, $default = null)
 * @method mixed validated(array|string $key = null, $default = null)
 * @method mixed get(string $key, $default = null)
 * @method mixed all(array|string $key = null, $default = null)
 * @method self merge(array $to_merge)
 * @method string url()
 */
abstract class CrudRequest extends FormRequest implements IParsableRequest
{
    /**
     * @var string|array<int,string>
     */
    protected string|array $primaryKey = 'id';

    protected ?Model $model = null;

    public function rules(): array
    {
        return [
            'connection' => ['string', 'sometimes'],
        ];
    }

    final public function getPrimaryKey(): array|string
    {
        return $this->primaryKey;
    }

    #[Override]
    public function parsed(): CrudRequestData
    {
        /** @phpstan-ignore method.notFound */
        return new CrudRequestData($this, $this->resolveMainEntity(), $this->validated(), $this->primaryKey ?? 'id', $this->input('module'));
    }

    /**
     * The entity of the address; the input names it only when the address does not.
     */
    protected function resolveMainEntity(): string
    {
        /** @var string|null $entity */
        $entity = $this->route('entity') ?? $this->input('entity');

        return (string) ($entity ?? '');
    }

    protected function resolveModule(): ?string
    {
        /** @var string|null $module */
        $module = $this->route('module') ?? $this->input('module');

        if ($module === null || $module === '') {
            return null;
        }

        $studly_module = Str::studly($module);
        $registered_module = $this->resolveRegisteredModuleName($module, $studly_module);

        if ($registered_module !== null) {
            return $registered_module;
        }

        if (Module::has($module)) {
            return $module;
        }

        if (Module::has($studly_module)) {
            return $studly_module;
        }

        return $module;
    }

    #[Override]
    protected function prepareForValidation(): void
    {
        $connection = $this->connection ?? null;
        $entity = $this->resolveMainEntity();
        $module = $this->resolveModule();

        try {
            /** @phpstan-ignore method.notFound */
            $this->model = DynamicEntity::resolve($entity, $connection, [], null, $module);
        } catch (EntityNotFoundException $exception) {
            // The answer of {@see CrudEntityGuard} for an entity that is not served. Any other fault stays an error.
            throw new NotFoundHttpException('Entity not found.', $exception);
        }

        CrudEntityGuard::assertServed($this->model);
        $this->primaryKey = $this->model->getKeyName();

        /** @phpstan-ignore method.notFound */
        $this->merge([
            'entity' => $entity,
            'module' => $module,
        ]);
    }

    private function resolveRegisteredModuleName(string $module, string $studly_module): ?string
    {
        if (! function_exists('modules')) {
            return null;
        }

        /** @var list<string> $registered_modules */
        $registered_modules = modules(false, false, false);

        foreach ($registered_modules as $registered_module) {
            if (strcasecmp($registered_module, $module) === 0 || strcasecmp($registered_module, $studly_module) === 0) {
                return $registered_module;
            }
        }

        return null;
    }
}
