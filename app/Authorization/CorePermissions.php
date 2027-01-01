<?php

declare(strict_types=1);

namespace Laraplate\Core\Authorization;

use Laraplate\Core\Authorization\Contracts\DeclaresPermissions;
use Laraplate\Core\Models\Approval;
use Laraplate\Core\Models\Disapproval;
use Laraplate\Core\Models\ImportRowError;
use Laraplate\Core\Models\MediaDraft;
use Laraplate\Core\Models\Notification;
use Laraplate\Core\Models\OutboxEvent;
use Laraplate\Core\Models\PrivacyExport;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Models\SeedRun;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionEpoch;
use Laraplate\Core\Models\VersionSet;
use Override;

/**
 * Core declares the entry to the backoffice, beyond the generic verbs
 * `permission:refresh` already generates, and the bookkeeping nobody addresses
 * as an entity.
 */
final class CorePermissions implements DeclaresPermissions
{
    /**
     * Entering the backoffice, on the table of the accounts. What a person does inside is asked again, record by
     * record, with the permissions of the tables.
     */
    public const string BACKOFFICE = 'backoffice';

    #[Override]
    public static function operations(): array
    {
        return [User::class => [self::BACKOFFICE]];
    }

    /**
     * Rows written as a side effect of an action authorized somewhere else.
     *
     * Approving a record is gated by `approve` on the record, so the vote row
     * needs no permission of its own; the same holds for the version set behind
     * a versioned write, the outbox row behind a published event, the origin row
     * behind an imported record, the draft bucket behind an upload, and the
     * notification a user reads through its own user-scoped endpoint rather than
     * through the CRUD engine. {@see Version} and
     * {@see \Laraplate\Core\Models\Modification} are already excluded by the
     * command's own blacklist; these complete the same subsystems, which were
     * excluded only halfway.
     */
    #[Override]
    public static function excludedModels(): array
    {
        return [
            Approval::class,
            Disapproval::class,
            ImportRowError::class,
            MediaDraft::class,
            Notification::class,
            OutboxEvent::class,
            PrivacyExport::class,
            RecordOrigin::class,
            SeedRun::class,
            // The history is read only through its root, with `history` and the root's ACL: a permission on the
            // table itself would list the past of records the reader is not allowed to see.
            Version::class,
            VersionEpoch::class,
            VersionSet::class,
        ];
    }
}
