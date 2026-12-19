<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

use Illuminate\Routing\Redirector;
use Laraplate\Core\Http\Requests\ModifyRequest;

/**
 * The records a write request names (spec 2026-12-17-crud-write-routes-take-many-records-design.md): the verb of the
 * route and one body per record, each the body its single-record request takes.
 */
final class ManyRecordsData extends CrudRequestData
{
    /**
     * @var list<string>
     */
    public const array VERBS = ['insert', 'update', 'delete', 'activate', 'inactivate', 'lock', 'unlock'];

    /**
     * @param  array<string, mixed>  $validated
     * @param  string|array<string>  $primaryKey
     * @param  list<array<string, mixed>>  $records
     * @param  bool  $sharedPatch  the records are one patch on a list of keys, not bodies of their own
     */
    public function __construct(
        ModifyRequest $request,
        string $mainEntity,
        array $validated,
        string|array $primaryKey,
        ?string $module,
        public readonly string $verb,
        public readonly array $records,
        public readonly bool $sharedPatch = false,
    ) {
        parent::__construct($request, $mainEntity, $validated, $primaryKey, $module);
    }

    /**
     * The request the single write of this verb takes for one record, validated by the same rules: a record whose
     * fields the model refuses is a refusal of that record, and a list can never skip a validation the single write
     * has. Only an insert or an update carries fields to validate; the other verbs name a record and write none of
     * its fields, so they validate by the key only, as a delete does (the single activate and inactivate routes
     * would ask for the model's required fields).
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function forRecord(int $index): ModifyRequestData
    {
        $body = $this->records[$index];

        if ($this->connection !== null && ! array_key_exists('connection', $body)) {
            $body['connection'] = $this->connection;
        }

        $validated_as = in_array($this->verb, ['insert', 'update'], true) ? $this->verb : 'delete';
        $single = ModifyRequest::create(
            sprintf('/crud/%s/%s/%s', $validated_as, $this->module ?? 'core', $this->mainEntity),
            match ($this->verb) {
                'insert' => 'POST',
                'delete' => 'DELETE',
                default => 'PATCH',
            },
            $body,
        );
        // The body is the list's JSON, read once: the single request carries its own as form input.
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
