<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Versioning\Exceptions\RecoveryRefusedException;
use Laraplate\Core\Versioning\HardDeleteRecovery;
use Override;

/**
 * Recreates a record deleted for good from its snapshot (D29), as the backoffice page does: recovering is for the
 * console and superadmins only (D63).
 */
final class RecoverDeletedRecordCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'versions:recover {model : The model class or its morph alias} {id : The key of the deleted record}';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Recover a record deleted for good from its snapshot <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(HardDeleteRecovery $recovery): int
    {
        $model = (string) $this->argument('model');
        $class = Relation::getMorphedModel($model) ?? $model;

        if (! class_exists($class) || ! is_a($class, Model::class, true)) {
            $this->error(sprintf("'%s' is not a model class or a morph alias.", $model));

            return self::FAILURE;
        }

        $id = (string) $this->argument('id');

        try {
            $report = $recovery->recover($class, ctype_digit($id) ? (int) $id : $id);
        } catch (RecoveryRefusedException $exception) {
            $this->error(sprintf('[%s] %s', $exception->reason, $exception->getMessage()));

            return self::FAILURE;
        }

        $this->info(sprintf('Recovered %s #%s.', $class, (string) $report->record->getKey()));

        foreach ($report->skippedSubjects as $relation => $ids) {
            $this->warn(sprintf("Not linked again through '%s', the records are gone: %s", $relation, implode(', ', array_map(strval(...), $ids))));
        }

        return self::SUCCESS;
    }
}
