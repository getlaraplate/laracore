<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Exceptions;

use RuntimeException;

/**
 * A compaction that may not run, refused before any write, with the reason the console shows (D18, D59).
 */
final class CompactionRefusedException extends RuntimeException
{
    public const string NO_ANCHOR = 'no-anchor';

    public const string NOT_ATOMIC = 'not-atomic';

    public const string EPOCH_CHANGED = 'epoch-changed';

    public const string NOT_A_REVISION_OF_THIS_RECORD = 'not-a-revision-of-this-record';

    public const string DELETED_RECORD = 'deleted-record';

    private const array MESSAGES = [
        self::NO_ANCHOR => 'The record has no complete anchor at or before the cut-off.',
        self::NOT_ATOMIC => 'A revision between the anchor and the cut-off was not captured atomically: %s.',
        self::EPOCH_CHANGED => 'The schema of the record changed between the anchor and the cut-off.',
        self::NOT_A_REVISION_OF_THIS_RECORD => 'The cut-off is not a revision of this record.',
        self::DELETED_RECORD => 'The record was deleted for good: its snapshot is not compacted.',
    ];

    /**
     * @param  list<int>  $sets  the sets the reason names
     */
    public function __construct(public readonly string $reason, public readonly array $sets = [])
    {
        parent::__construct(sprintf(self::MESSAGES[$reason] ?? $reason, implode(', ', $sets)));
    }
}
