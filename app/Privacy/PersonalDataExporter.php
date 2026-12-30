<?php

declare(strict_types=1);

namespace Laraplate\Core\Privacy;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use Laraplate\Core\Models\PrivacyExport;
use Laraplate\Core\Models\User;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use ZipArchive;

/**
 * Exports the personal data of one subject: the columns its {@see PersonalDataMap} classifies, the rows its declared paths
 * reach and the files of its declared media collections, in one zip with a `data.json`. A column no map classifies is not
 * exported. Everything is read as the person who runs the export: a path or a collection that person may not read is left
 * out and named in the `skipped` list of the archive. The run writes the archive and one {@see PrivacyExport} row, with
 * keys and no personal value. The history and the search indexes are not exported.
 */
final readonly class PersonalDataExporter
{
    private const string DIRECTORY = 'privacy-exports';

    public function __construct(private PersonalDataRegistry $registry) {}

    /**
     * Load a subject as the person who runs the export, so the model's own read check applies to the subject too.
     *
     * @throws InvalidArgumentException when no subject has the alias
     * @throws AuthorizationException when the actor may not read the subject
     */
    public function find(string $alias, string $key, User $actor): ?Model
    {
        $model = $this->registry->for($alias)['model'];

        return $this->asActor($actor, static fn (): ?Model => $model::query()->find($key));
    }

    /**
     * @throws InvalidArgumentException when the model is not a registered subject
     * @throws JsonException
     * @throws RuntimeException when the archive cannot be written
     *
     * @return string The absolute path of the archive, on the `local` disk
     */
    public function export(Model $subject, User $actor): string
    {
        $alias = $this->registry->aliasOf($subject);

        if ($alias === null) {
            throw new InvalidArgumentException(sprintf('%s is not a registered subject. Choose from: %s.', $subject::class, implode(', ', $this->registry->aliases()) ?: 'none registered'));
        }

        $map = $this->registry->for($alias)['map'];

        /** @var array{rows: array<string, list<array<string, mixed>>>, files: list<array<string, string>>, skipped: list<array{path: string, reason: string}>, contents: array<string, string>} $collected */
        $collected = $this->asActor($actor, fn (): array => $this->collect($subject, $map));

        $archive = $this->write($alias, $subject, $actor, $map, $collected);

        PrivacyExport::query()->create([
            'subject_alias' => $alias,
            'subject_id' => $this->keyOf($subject),
            'exported_by' => $actor->id,
        ]);

        return $archive;
    }

    /**
     * @return array{rows: array<string, list<array<string, mixed>>>, files: list<array<string, string>>, skipped: list<array{path: string, reason: string}>, contents: array<string, string>}
     */
    private function collect(Model $subject, PersonalDataMap $map): array
    {
        $state = ['rows' => [], 'files' => [], 'skipped' => [], 'contents' => []];
        $seen = [$subject::class . '#' . $this->keyOf($subject) => true];

        $this->collectFiles($subject, $map, 'subject', $state);
        $this->follow($subject, $map, '', $seen, $state);

        return $state;
    }

    /**
     * Walk the paths of a map, and the paths of the maps of the rows they reach. A row reached twice, by a cycle or by two
     * paths, is exported once.
     *
     * @param  array<string, true>  $seen
     * @param  array{rows: array<string, list<array<string, mixed>>>, files: list<array<string, string>>, skipped: list<array{path: string, reason: string}>, contents: array<string, string>}  $state
     */
    private function follow(Model $model, PersonalDataMap $map, string $prefix, array &$seen, array &$state): void
    {
        foreach ($map->paths as $relation) {
            $path = $prefix . $relation;
            $related = $model->{$relation}()->getRelated();
            $relatedMap = $this->registry->mapFor($related::class);

            if (! $relatedMap instanceof PersonalDataMap) {
                $state['skipped'][] = ['path' => $path, 'reason' => sprintf('%s has no personal data classification', $related::class)];

                continue;
            }

            try {
                $models = $model->{$relation}()->get();
            } catch (AuthorizationException) {
                $state['skipped'][] = ['path' => $path, 'reason' => 'the person running the export may not read it'];

                continue;
            }

            foreach ($models as $row) {
                $identity = $row::class . '#' . $this->keyOf($row);

                if (isset($seen[$identity])) {
                    continue;
                }

                $seen[$identity] = true;
                $state['rows'][$path][] = $this->row($row, $relatedMap);
                $this->collectFiles($row, $relatedMap, $path, $state);
                $this->follow($row, $relatedMap, $path . '.', $seen, $state);
            }
        }
    }

    /**
     * @param  array{rows: array<string, list<array<string, mixed>>>, files: list<array<string, string>>, skipped: list<array{path: string, reason: string}>, contents: array<string, string>}  $state
     */
    private function collectFiles(Model $model, PersonalDataMap $map, string $path, array &$state): void
    {
        if ($map->files === []) {
            return;
        }

        if (! $model instanceof HasMedia) {
            return;
        }

        foreach ($map->files as $collection) {
            try {
                /** @var iterable<Media> $media */
                $media = $model->getMedia($collection);

                foreach ($media as $item) {
                    $entry = sprintf('files/%s/%s-%s', $collection, $this->keyOf($item), $item->file_name);
                    $state['contents'][$entry] = (string) stream_get_contents($item->stream());
                    $state['files'][] = ['path' => $path, 'table' => $model->getTable(), 'id' => $this->keyOf($model), 'collection' => $collection, 'entry' => $entry];
                }
            } catch (AuthorizationException) {
                $state['skipped'][] = ['path' => $path . ':' . $collection, 'reason' => 'the person running the export may not read it'];
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Model $model, PersonalDataMap $map): array
    {
        return ['table' => $model->getTable(), 'id' => $this->keyOf($model), 'columns' => $this->columns($model, $map)];
    }

    /**
     * @return array<string, mixed>
     */
    private function columns(Model $model, PersonalDataMap $map): array
    {
        $columns = [];

        foreach ($map->columnNames() as $name) {
            $columns[$name] = $model->getAttribute($name);
        }

        return $columns;
    }

    /**
     * @param  array{rows: array<string, list<array<string, mixed>>>, files: list<array<string, string>>, skipped: list<array{path: string, reason: string}>, contents: array<string, string>}  $collected
     *
     * @throws JsonException
     * @throws RuntimeException
     */
    private function write(string $alias, Model $subject, User $actor, PersonalDataMap $map, array $collected): string
    {
        $data = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => $actor->id,
            'subject' => ['alias' => $alias, 'id' => $this->keyOf($subject), 'columns' => $this->columns($subject, $map)],
            'rows' => $collected['rows'],
            'files' => $collected['files'],
            'skipped' => $collected['skipped'],
        ];

        $temporary = tempnam(sys_get_temp_dir(), 'privacy-export-');

        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary file for the archive.');
        }

        $zip = new ZipArchive();

        if ($zip->open($temporary, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the archive.');
        }

        $zip->addFromString('data.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        foreach ($collected['contents'] as $entry => $content) {
            $zip->addFromString($entry, $content);
        }

        $zip->close();

        $relative = sprintf('%s/%s-%s-%s.zip', self::DIRECTORY, $alias, $this->keyOf($subject), now()->format('YmdHis'));
        $stream = fopen($temporary, 'rb');

        if ($stream === false) {
            unlink($temporary);

            throw new RuntimeException('Cannot read the archive back to store it.');
        }

        try {
            Storage::disk('local')->writeStream($relative, $stream);
        } finally {
            fclose($stream);
            unlink($temporary);
        }

        return Storage::disk('local')->path($relative);
    }

    /**
     * The key of a model as the string the archive and the audit row hold.
     *
     * @throws RuntimeException when the model has no scalar key
     */
    private function keyOf(Model $model): string
    {
        $key = $model->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new RuntimeException(sprintf('%s has no scalar key to export.', $model::class));
        }

        return (string) $key;
    }

    /**
     * Run a callback with the actor as the authenticated user, so the select check of every model it reads is the actor's,
     * then put back whoever was authenticated.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asActor(User $actor, callable $callback): mixed
    {
        $guard = Auth::guard();
        $previous = $guard->user();
        $guard->setUser($actor);

        try {
            return $callback();
        } finally {
            if ($previous instanceof Authenticatable) {
                $guard->setUser($previous);
            } else {
                $guard->forgetUser();
            }
        }
    }
}
