<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

/**
 * Marks a model the generic CRUD does not serve at all, for reads as for writes and for a superadmin too: its rows are
 * reached only through a dedicated surface, and the CRUD answers as for an entity that does not exist
 * ({@see \Laraplate\Core\Services\Crud\CrudEntityGuard}). The history tables are such models: the history of a record
 * is read through the record (the history route), and the snapshots of records deleted for good only from the
 * backoffice page (D63).
 */
interface NotServedByCrud {}
