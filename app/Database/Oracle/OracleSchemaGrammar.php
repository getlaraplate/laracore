<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Oracle;

use Illuminate\Support\Fluent;
use Override;
use Yajra\Oci8\Schema\Grammars\OracleGrammar;

/**
 * The Oracle schema grammar Laraplate's migrations need.
 *
 * yajra/laravel-oci8 compiles every `dateTime()` column as a DATE, whatever its precision. A DATE holds whole seconds
 * and refuses a value with a fraction (ORA-01830), so a `dateTime($column, 3)` could not store the milliseconds every
 * other engine keeps. Here a `dateTime()` with a precision becomes a `timestamp(p)`, as `timestamp()` already does.
 * A `dateTime()` without one stays a DATE.
 */
final class OracleSchemaGrammar extends OracleGrammar
{
    /**
     * @param  Fluent<string, mixed>  $column
     */
    #[Override]
    protected function typeDateTime(Fluent $column): string
    {
        $precision = $column->get('precision');

        if (is_int($precision) && $precision > 0) {
            return $this->typeTimestamp($column);
        }

        return parent::typeDateTime($column);
    }
}
