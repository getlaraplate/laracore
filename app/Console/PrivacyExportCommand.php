<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Laraplate\Core\Models\User;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Privacy\PersonalDataExporter;
use Laraplate\Core\Privacy\PersonalDataRegistry;
use Override;

/**
 * Export the personal data of a subject, a user or a CRM contact, to a zip on the local disk. The export honours the
 * permissions of the user named by `--user`, and records who exported whom.
 */
final class PrivacyExportCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'privacy:export
        {subject : The subject as alias:key, for example user:12 or crm_contact:7}
        {--user= : The key of the user who runs the export; required}';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Export the personal data of a subject to an archive <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Execute the console command.
     */
    public function handle(PersonalDataRegistry $registry, PersonalDataExporter $exporter): int
    {
        $actor_key = $this->option('user');

        if (! is_string($actor_key) || $actor_key === '') {
            $this->components->error('The export honours the permissions of whoever runs it: pass --user=<key of the user>.');

            return self::FAILURE;
        }

        $subject = (string) $this->argument('subject');

        if (! str_contains($subject, ':')) {
            $this->components->error('The subject is alias:key, for example user:12. Choose an alias from: ' . implode(', ', $registry->aliases()) . '.');

            return self::FAILURE;
        }

        [$alias, $key] = explode(':', $subject, 2);

        try {
            $registry->for($alias);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $actor = user_class()::query()->find($actor_key);

        if (! $actor instanceof User) {
            $this->components->error("No user with key {$actor_key} to run the export as.");

            return self::FAILURE;
        }

        try {
            $record = $exporter->find($alias, $key, $actor);

            if ($record === null) {
                $this->components->error("No {$alias} with key {$key}.");

                return self::FAILURE;
            }

            $this->line($exporter->export($record, $actor));
        } catch (AuthorizationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
