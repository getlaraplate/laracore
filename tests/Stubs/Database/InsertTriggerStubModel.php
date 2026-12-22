<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasInsertTrigger;
use Override;

/**
 * A model with {@see HasInsertTrigger} on the scripted SQL Server connection a test gives it.
 */
final class InsertTriggerStubModel extends Model
{
    use HasInsertTrigger;

    public static ?SqlServerScriptedConnection $scripted = null;

    public $timestamps = false;

    protected $table = 'trigger_stub';

    protected $guarded = [];

    #[Override]
    public function getConnection(): Connection
    {
        return self::$scripted ?? parent::getConnection();
    }
}
