<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Support\ModuleWriteGuard;
use Override;
use ReflectionClass;
use Throwable;
use TypeError;

class MakeModelTranslatableCommand extends Command
{
    /**
     * Column type names considered translatable (string-like and JSON types across DB drivers).
     */
    private const array TRANSLATABLE_TYPE_NAMES = [
        'varchar', 'char', 'character', 'character varying', 'bpchar',
        'text', 'tinytext', 'mediumtext', 'longtext',
        'json', 'jsonb',
    ];

    private const array JSON_TYPE_NAMES = ['json', 'jsonb'];

    /**
     * Columns to never propose as translatable.
     */
    private const array EXCLUDED_COLUMNS = [
        'id', 'created_at', 'updated_at', 'deleted_at',
        'locale', 'password', 'remember_token',
        'is_deleted', 'is_locked', 'locked_at', 'locked_by',
        'email_verified_at',
    ];

    #[Override]
    protected $signature = 'make:model-translatable';

    #[Override]
    protected $description = 'Make an existing model translatable with HasTranslations trait, translation table and data migration <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(): int
    {
        $all_models = models(false);
        $available = array_filter(
            $all_models,
            static fn (string $model): bool => ! Str::contains($model, 'Translation')
                && ! class_uses_trait($model, HasTranslations::class),
        );

        if ($available === []) {
            $this->error('No models without HasTranslations trait found.');

            return Command::FAILURE;
        }

        $choice = select(
            label: 'Select the model to make translatable',
            options: $available,
            required: true,
        );

        $model_full_name = is_int($choice) ? ($available[$choice] ?? null) : $choice;

        if (! is_string($model_full_name) || $model_full_name === '') {
            return Command::FAILURE;
        }

        if (! is_subclass_of($model_full_name, Model::class)) {
            return Command::FAILURE;
        }

        $this->assertOutputsWritable($model_full_name);

        $model_instance = new $model_full_name();
        $table_name = $model_instance->getTable();
        $schema = $model_instance->getConnection()->getSchemaBuilder();

        if (! $schema->hasTable($table_name)) {
            $this->error("Table '{$table_name}' does not exist. Run migrations first.");

            return Command::FAILURE;
        }

        $this->info("Inspecting table '{$table_name}'...");

        $raw_columns = $schema->getColumns($table_name);
        $translatable = array_values(array_filter(
            $raw_columns,
            $this->isTranslatableColumn(...),
        ));

        if ($translatable === []) {
            $this->error("No translatable (string/text/json) columns found on '{$table_name}'.");

            return Command::FAILURE;
        }

        $options = [];

        foreach ($translatable as $col) {
            $options[$col['name']] = sprintf(
                '%s (%s%s)',
                $col['name'],
                $col['type'],
                $col['nullable'] ? ', nullable' : '',
            );
        }

        $selected_names = multiselect(
            label: 'Select columns to make translatable',
            options: $options,
            required: true,
        );

        $selected_columns = array_values(array_filter(
            $translatable,
            static fn (array $col): bool => in_array($col['name'], $selected_names, true),
        ));

        $model_class_name = class_basename($model_full_name);
        $translation_class_name = $model_class_name . 'Translation';
        $translation_full_name = Str::replaceLast(
            $model_class_name,
            'Translations\\' . $translation_class_name,
            $model_full_name,
        );
        $model_singular = Str::singular($table_name);
        $model_fk = $model_singular . '_id';
        $translation_table = $table_name . '_translations';

        if ($schema->hasTable($translation_table)) {
            $this->error("Translation table '{$translation_table}' already exists.");

            return Command::FAILURE;
        }

        $this->newLine();
        $this->info('Summary of changes:');
        $this->line("  Translation model : {$translation_full_name}");
        $this->line("  Translation table : {$translation_table}");
        $this->line("  Foreign key       : {$model_fk}");
        $this->line('  Translatable cols : ' . implode(', ', $selected_names));
        $this->newLine();

        if (! confirm('Proceed?', true)) {
            $this->info('Aborted.');

            return Command::SUCCESS;
        }

        ['class' => $new_class_path, 'migration' => $new_migration_path] = $this->outputPaths($model_full_name);

        $this->newLine();
        $this->info('Creating translation model...');

        $result = $this->createTranslationModel(
            $table_name,
            $model_full_name,
            $model_class_name,
            $translation_full_name,
            $translation_class_name,
            $model_fk,
            $model_singular,
            $selected_columns,
            $new_class_path,
        );

        if ($result !== Command::SUCCESS) {
            return $result; // @codeCoverageIgnore
        }

        $this->info('Creating migration...');

        $this->createTranslatableMigration(
            $translation_table,
            $translation_table,
            $model_fk,
            $model_singular,
            $selected_columns,
            $new_migration_path,
        );

        $this->info('Adding HasTranslations trait to model...');
        $selected_field_names = array_values(array_filter($selected_names, is_string(...)));
        $this->addTraitToModel($model_full_name, $selected_field_names);

        $this->newLine();
        $this->info('All done! Review the generated files then run `php artisan migrate`.');

        return Command::SUCCESS;
    }

    /**
     * Refuses, before any prompt or write, a model whose file or generated files would land inside a vendor module.
     *
     * @param  class-string<Model>  $model_full_name
     */
    private function assertOutputsWritable(string $model_full_name): void
    {
        $guard = resolve(ModuleWriteGuard::class);
        $paths = $this->outputPaths($model_full_name);

        $guard->assertWritable($paths['class']);
        $guard->assertWritable($paths['migration']);
        $guard->assertWritable((string) new ReflectionClass($model_full_name)->getFileName());
    }

    /**
     * The directories of the translation model and of the migration: inside the module whose root contains the model,
     * or under the application's app and database folders.
     *
     * @return array{class: string, migration: string}
     */
    private function outputPaths(string $model_full_name): array
    {
        $models_subpath = config('modules.paths.generator.model.path', 'Models');
        $migrations_subpath = config('modules.paths.generator.migration.path', 'database/migrations');
        $models_subpath = is_string($models_subpath) ? $models_subpath : 'Models';
        $migrations_subpath = is_string($migrations_subpath) ? $migrations_subpath : 'database/migrations';

        $module = resolve(IModuleNamespaceResolver::class)->moduleOfClass($model_full_name);

        if ($module !== null && ($models_subpath !== 'Models' || $migrations_subpath !== 'database/migrations')) {
            return [
                'class' => module_path($module, $models_subpath . '/Translations/'),
                'migration' => module_path($module, $migrations_subpath . '/'),
            ];
        }

        return ['class' => app_path('Models/Translations/'), 'migration' => database_path('migrations/')];
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool, auto_increment: bool}  $column
     */
    private function isTranslatableColumn(array $column): bool
    {
        if (in_array($column['name'], self::EXCLUDED_COLUMNS, true)) {
            return false;
        }

        if (str_ends_with((string) $column['name'], '_id')) {
            return false;
        }

        if ($column['auto_increment']) {
            return false;
        }

        return in_array($column['type_name'], self::TRANSLATABLE_TYPE_NAMES, true);
    }

    /**
     * @param  array<int, array{name: string, type_name: string, type: string, nullable: bool, auto_increment: bool}>  $selected_columns
     */
    private function createTranslationModel(
        string $table_name,
        string $model_full_name,
        string $model_class_name,
        string $translation_full_name,
        string $translation_class_name,
        string $model_fk,
        string $model_singular,
        array $selected_columns,
        string $new_class_path,
    ): int {
        $stub_path = dirname(__DIR__, 2) . '/stubs/translation.stub';
        $stub = file_get_contents($stub_path);

        if ($stub === false) {
            $this->error('Could not read translation stub file.');

            return Command::FAILURE;
        }

        $translation_namespace = Str::beforeLast($translation_full_name, '\\');
        $fillable_names = array_map(fn (array $col) => $col['name'], $selected_columns);

        $fillable_str = implode(",\n        ", array_map(
            fn (string $name): string => "'{$name}'",
            $fillable_names,
        ));

        if ($fillable_str !== '') {
            $fillable_str .= ',';
        }

        $casts = [];

        foreach ($selected_columns as $col) {
            if (in_array($col['type_name'], self::JSON_TYPE_NAMES, true)) {
                $casts[$col['name']] = 'array';
            }
        }

        $casts_str = implode(",\n            ", array_map(
            fn (int|string $field, string $type): string => "'{$field}' => '{$type}'",
            array_keys($casts),
            $casts,
        ));

        if ($casts_str !== '') {
            $casts_str .= ',';
        }

        if (! class_exists($model_full_name)) {
            $this->error('Invalid model class selected.');

            return Command::FAILURE;
        }

        $reflection = new ReflectionClass($model_full_name);
        $model_hidden = $reflection->hasProperty('hidden')
            ? $reflection->getProperty('hidden')->getDefaultValue()
            : [];

        if (! is_array($model_hidden)) {
            $model_hidden = [];
        }

        $model_hidden = array_values(array_filter($model_hidden, is_string(...)));

        $translation_hidden = array_values(array_intersect($model_hidden, $fillable_names));
        $hidden_str = implode(",\n        ", array_map(
            static fn (string $hidden): string => "'{$hidden}'",
            $translation_hidden,
        ));

        if ($hidden_str !== '') {
            $hidden_str .= ',';
        }

        $stub = str_replace('[TRANSLATION_NAMESPACE]', $translation_namespace, $stub);
        $stub = str_replace('[TRANSLATION_CLASS_NAME]', $translation_class_name, $stub);
        $stub = str_replace('[TRANSLATION_TABLE_NAME]', $table_name, $stub);
        $stub = str_replace('[MODEL_FULL_NAME]', $model_full_name, $stub);
        $stub = str_replace('[MODEL_CLASS_NAME]', $model_class_name, $stub);
        $stub = str_replace('[MODEL_RELATION]', $model_singular, $stub);
        $stub = str_replace('[MODEL_FK]', $model_fk, $stub);
        $stub = str_replace('[FILLABLE_ATTTRIBUTES]', $fillable_str, $stub);
        $stub = str_replace('[CASTS_ATTRIBUTES]', $casts_str, $stub);
        $stub = str_replace('[HIDDEN_ATTRIBUTES]', $hidden_str, $stub);
        $stub = str_replace('[main_relation]', $model_singular, $stub);
        $stub = str_replace('BelongsTo<Author>', 'BelongsTo<' . $model_class_name . '>', $stub);

        $stub = str_replace(
            'extends Model',
            'extends Model implements ITranslated',
            $stub,
        );

        $stub = str_replace(
            "use {$model_full_name};",
            "use {$model_full_name};\nuse Laraplate\\Core\\Services\\Translation\\Definitions\\ITranslated;",
            $stub,
        );

        $new_class_file = $new_class_path . $translation_class_name . '.php';

        try {
            if (! file_exists($new_class_path)) {
                mkdir($new_class_path, 0755, true);
            }

            file_put_contents($new_class_file, $stub);
        } catch (Throwable $e) { // @codeCoverageIgnoreStart
            $this->error('Error creating translation model: ' . $e->getMessage());

            if (file_exists($new_class_file)) {
                unlink($new_class_file);
            }

            return Command::FAILURE;
        } // @codeCoverageIgnoreEnd

        $this->line("  Created: {$new_class_file}");

        return Command::SUCCESS;
    }

    /**
     * Create translatable migration file.
     *
     * Supports both call signatures:
     * - New: (table, translation_table, model_fk, model_singular, selected_columns, migration_path)
     * - Legacy: (table, translation_table, translation_class, model_fk, model_singular, selected_columns, migration_path)
     *
     * @param  array<int, array<string, mixed>>|string  $selected_columns_or_model_singular
     * @param  array<int, array<string, mixed>>|string  $migration_path_or_selected_columns
     */
    private function createTranslatableMigration(
        string $table_name,
        string $translation_table,
        string $model_fk_or_translation_class,
        string $model_singular_or_model_fk,
        array|string $selected_columns_or_model_singular,
        array|string $migration_path_or_selected_columns,
        ?string $legacy_migration_path = null,
    ): void {
        $model_fk = $model_fk_or_translation_class;
        $model_singular = $model_singular_or_model_fk;
        $selected_columns = [];
        $migration_path = '';

        if (is_array($selected_columns_or_model_singular) && is_string($migration_path_or_selected_columns)) {
            // New signature
            $selected_columns = $selected_columns_or_model_singular;
            $migration_path = $migration_path_or_selected_columns;
        } elseif (
            is_string($selected_columns_or_model_singular)
            && is_array($migration_path_or_selected_columns)
            && is_string($legacy_migration_path)
        ) {
            // Legacy signature
            $model_fk = $model_singular_or_model_fk;
            $model_singular = $selected_columns_or_model_singular;
            $selected_columns = $migration_path_or_selected_columns;
            $migration_path = $legacy_migration_path;
        } else {
            throw new TypeError('Invalid arguments for createTranslatableMigration');
        }

        $stub_path = dirname(__DIR__, 2) . '/stubs/make_model_translatable_migration.stub';
        $stub = file_get_contents($stub_path);

        if ($stub === false) {
            throw new TypeError('Could not read migration stub file.');
        }

        $i3 = str_repeat(' ', 12);
        $i4 = str_repeat(' ', 16);
        $i5 = str_repeat(' ', 20);
        $i7 = str_repeat(' ', 28);

        $translated_fields = implode("\n", array_map(
            fn (array $col): string => $i3 . $this->columnToBlueprintCode($this->normalizeSchemaColumn($col)),
            $selected_columns,
        ));

        $insert_fields = implode("\n", array_map(
            function (array $col) use ($i5): string {
                $column = $this->normalizeSchemaColumn($col);

                return "{$i5}'{$column['name']}' => \$row->{$column['name']},";
            },
            $selected_columns,
        ));

        $col_names_list = implode("\n", array_map(
            function (array $col) use ($i4): string {
                $column = $this->normalizeSchemaColumn($col);

                return "{$i4}'{$column['name']}',";
            },
            $selected_columns,
        ));
        $drop_columns = "{$i3}\$table->dropColumn([\n{$col_names_list}\n{$i3}]);";

        $restore_columns = implode("\n", array_map(
            fn (array $col): string => $i3 . $this->columnToBlueprintCode($this->normalizeSchemaColumn($col)),
            $selected_columns,
        ));

        $restore_fields = implode("\n", array_map(
            function (array $col) use ($i7): string {
                $column = $this->normalizeSchemaColumn($col);

                return "{$i7}'{$column['name']}' => \$translation->{$column['name']},";
            },
            $selected_columns,
        ));

        $stub = str_replace('[TRANSLATION_TABLE_NAME]', $translation_table, $stub);
        $stub = str_replace('[MODEL_FK]', $model_fk, $stub);
        $stub = str_replace('[MODEL_TABLE]', $table_name, $stub);
        $stub = str_replace('[MODEL_SINGULAR]', $model_singular, $stub);
        $stub = str_replace('[TRANSLATED_FIELDS]', $translated_fields, $stub);
        $stub = str_replace('[INSERT_FIELDS]', $insert_fields, $stub);
        $stub = str_replace('[DROP_COLUMNS]', $drop_columns, $stub);
        $stub = str_replace('[RESTORE_COLUMNS]', $restore_columns, $stub);
        $stub = str_replace('[RESTORE_FIELDS]', $restore_fields, $stub);

        $migration_name = now()->format('Y_m_d_His')
            . '_create_'
            . $translation_table
            . '_table.php';

        file_put_contents($migration_path . $migration_name, $stub);

        $this->line("  Created: {$migration_path}{$migration_name}");
    }

    /**
     * @param  list<string>  $field_names
     */
    private function addTraitToModel(string $model_full_name, array $field_names): void
    {
        if (! is_subclass_of($model_full_name, Model::class)) {
            $this->warn('Invalid model class. Please add HasTranslations trait manually.');

            return;
        }

        $reflection = new ReflectionClass($model_full_name);
        $file_path = $reflection->getFileName();

        if (! is_string($file_path) || ! file_exists($file_path)) {
            $this->warn('Could not determine model file path. Please add HasTranslations trait manually.');

            return;
        }

        $content = file_get_contents($file_path);

        if ($content === false) {
            $this->warn('Could not read model file. Please add HasTranslations trait manually.');

            return;
        }

        $import_line = 'use Laraplate\\Core\\Models\\Concerns\\HasTranslations;';

        if (! str_contains($content, $import_line)) {
            preg_match_all('/^use [^;]+;$/m', $content, $matches, PREG_OFFSET_CAPTURE);

            $class_pos = false;

            foreach (["\nfinal class ", "\nabstract class ", "\nclass "] as $prefix) {
                $pos = mb_strpos($content, $prefix);

                if ($pos !== false) {
                    $class_pos = $pos;

                    break;
                }
            }

            if ($matches[0] !== [] && $class_pos !== false) {
                $last_import = null;

                foreach ($matches[0] as $match) {
                    if ($match[1] < $class_pos) {
                        $last_import = $match;
                    }
                }

                if ($last_import !== null) {
                    $insert_pos = $last_import[1] + mb_strlen($last_import[0]);
                    $content = mb_substr($content, 0, $insert_pos)
                        . "\n" . $import_line
                        . mb_substr($content, $insert_pos);
                }
            }
        }

        $trait_usage = 'use HasTranslations;';

        if (! str_contains($content, $trait_usage) && preg_match('/(class\s+\w+[^{]*\{\s*\n)/', $content, $matches, PREG_OFFSET_CAPTURE)) {
            $insert_pos = $matches[1][1] + mb_strlen($matches[1][0]);
            $content = mb_substr($content, 0, $insert_pos)
                . "    {$trait_usage}\n"
                . mb_substr($content, $insert_pos);
        }

        $content = $this->removeFieldsFromModel($content, $field_names);

        file_put_contents($file_path, $content);

        $this->line("  Updated: {$file_path}");
        $this->warn('  Please review the model for any remaining cleanup (hidden, appends, etc.).');
    }

    /**
     * @param  list<string>  $field_names
     */
    private function removeFieldsFromModel(string $content, array $field_names): string
    {
        $lines = explode("\n", $content);
        $context = 'normal';
        $depth = 0;
        $seen_bracket = false;
        $result = [];

        foreach ($lines as $line) {
            $trimmed = mb_trim($line);

            if ($context === 'normal') {
                if (str_contains($line, '$fillable') && str_contains($line, '=')) {
                    $context = 'fillable';
                    $depth = 0;
                    $seen_bracket = false;
                } elseif (str_contains($line, 'function casts(') || (str_contains($line, '$casts') && str_contains($line, '='))) {
                    $context = 'casts';
                    $depth = 0;
                    $seen_bracket = false;
                }
            }

            if ($context !== 'normal') {
                $open = mb_substr_count($line, '[') + mb_substr_count($line, '{');
                $close = mb_substr_count($line, ']') + mb_substr_count($line, '}');
                $depth += $open - $close;

                if ($open > 0 || $close > 0) {
                    $seen_bracket = true;
                }
            }

            $should_skip = false;

            if ($context !== 'normal') {
                foreach ($field_names as $name) {
                    if (preg_match("/'" . preg_quote((string) $name, '/') . "'/", $trimmed)) {
                        $should_skip = true;

                        break;
                    }
                }
            }

            if ($context !== 'normal' && $seen_bracket && $depth <= 0) {
                $context = 'normal';
            }

            if (! $should_skip) {
                $result[] = $line;
            }
        }

        return implode("\n", $result);
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool, auto_increment: bool}  $column
     */
    private function columnToBlueprintCode(array $column): string
    {
        $name = $column['name'];
        $type_name = $column['type_name'];
        $full_type = $column['type'];
        $nullable = $column['nullable'];

        $method = match ($type_name) {
            'varchar', 'character varying' => 'string',
            'char', 'character', 'bpchar' => 'char',
            'tinytext' => 'tinyText',
            'text' => 'text',
            'mediumtext' => 'mediumText',
            'longtext' => 'longText',
            'json', 'jsonb' => 'json',
            default => 'string',
        };

        $code = "\$table->{$method}('{$name}'";

        if (
            in_array($method, ['string', 'char'], true)
            && preg_match('/\((\d+)\)/', (string) $full_type, $matches)
        ) {
            $length = (int) $matches[1];

            if (! ($method === 'string' && $length === 255)) {
                $code .= ", {$length}";
            }
        }

        $code .= ')->nullable(' . ($nullable ? 'true' : 'false') . ')';

        return $code . "->comment('The translated {$name}');";
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array{name: string, type_name: string, type: string, nullable: bool, auto_increment: bool}
     */
    private function normalizeSchemaColumn(array $column): array
    {
        $name = $column['name'] ?? null;
        $type_name = $column['type_name'] ?? null;
        $type = $column['type'] ?? null;
        $nullable = $column['nullable'] ?? false;
        $auto_increment = $column['auto_increment'] ?? false;

        if (! is_string($name) || ! is_string($type_name) || ! is_string($type) || ! is_bool($nullable) || ! is_bool($auto_increment)) {
            throw new TypeError('Invalid schema column definition.');
        }

        return [
            'name' => $name,
            'type_name' => $type_name,
            'type' => $type,
            'nullable' => $nullable,
            'auto_increment' => $auto_increment,
        ];
    }
}
