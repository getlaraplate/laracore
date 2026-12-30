<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Enums\CoreTables;
use Override;

/**
 * Who exported whose personal data, and when. It holds the subject's alias and key and the exporter's key, never a
 * personal value. Extends the base Eloquent {@see Model}, like {@see SeedRun}: a ledger of what was done, which must not
 * be versioned or soft deleted, and which no CRUD route writes.
 *
 * @property int $id
 * @property string $subject_alias The kind of subject exported, as registered
 * @property string $subject_id The key of the subject
 * @property int|null $exported_by The user who ran the export
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 */
final class PrivacyExport extends Model
{
    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::PrivacyExports->value;

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'subject_alias',
        'subject_id',
        'exported_by',
    ];
}
