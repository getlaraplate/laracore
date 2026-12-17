<?php

declare(strict_types=1);

namespace Modules\Core\Casts;

use Illuminate\Routing\Redirector;
use InvalidArgumentException;
use Modules\Core\Http\Requests\BulkRequest;
use Modules\Core\Http\Requests\ModifyRequest;

/**
 * The validated body of a bulk write: the operation, the ids it names (each once, in the order given) and, for an
 * update, the changes every one of them receives.
 */
final class BulkRequestData extends CrudRequestData
{
    public protected(set) string $operation;

    /**
     * @var list<int|string>
     */
    public protected(set) array $ids = [];

    /**
     * @var array<string, mixed>
     */
    public protected(set) array $changes = [];

    /**
     * @param  array<string, mixed>  $validated
     * @param  string|array<string>  $primaryKey
     */
    public function __construct(BulkRequest $request, string $mainEntity, array $validated, string|array $primaryKey, ?string $module = null)
    {
        parent::__construct($request, $mainEntity, $validated, $primaryKey, $module);

        $this->operation = is_string($validated['operation'] ?? null) ? $validated['operation'] : '';
        $this->changes = is_array($validated['changes'] ?? null) ? $validated['changes'] : [];

        $integer_keys = $this->model->getKeyType() === 'int';

        foreach (is_array($validated['ids'] ?? null) ? $validated['ids'] : [] as $id) {
            if (! is_int($id) && ! is_string($id)) {
                continue;
            }

            // 5 and "5" are one record: the key is read as the type the model keys by.
            $id = $integer_keys ? (int) $id : $id;

            if (! in_array($id, $this->ids, true)) {
                $this->ids[] = $id;
            }
        }
    }

    /**
     * The request the single-record write of this operation takes for one id, validated by the same rules: a record
     * whose changes the model refuses is a refusal of that record, and a bulk write can never skip a validation the
     * single write has.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function forRecord(int|string $id): ModifyRequestData
    {
        throw_if(is_array($this->primaryKey), InvalidArgumentException::class, 'A bulk write needs a single-column primary key.');

        $verb = $this->operation;
        $body = $verb === 'update' ? $this->changes : [];
        $body[$this->primaryKey] = $id;

        if ($this->connection !== null) {
            $body['connection'] = $this->connection;
        }

        // The request validates by the verb in its url: only an update carries fields to validate. Activating,
        // inactivating and deleting name a record and write none of its fields, so they validate as a delete does
        // (the key only), where the single activate and inactivate routes would ask for the model's required fields.
        $validated_as = $verb === 'update' ? 'update' : 'delete';
        $single = ModifyRequest::create(
            sprintf('/crud/%s/%s/%s', $validated_as, $this->module ?? 'core', $this->mainEntity),
            $verb === 'delete' ? 'DELETE' : 'PATCH',
            $body,
        );
        // The body is the bulk one's JSON, read once: the single request carries its own as form input.
        $single->headers->replace($this->request->headers->all());
        $single->headers->remove('Content-Type');
        $single->headers->remove('Content-Length');
        $single->setUserResolver($this->request->getUserResolver());
        $single->setRouteResolver($this->request->getRouteResolver());

        if ($this->request->hasSession()) {
            $single->setLaravelSession($this->request->session());
        }

        $single->setContainer(app())->setRedirector(app(Redirector::class));
        $single->validateResolved();

        return $single->parsed();
    }
}
