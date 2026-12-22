<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\suggest;
use function Laravel\Prompts\table;
use function Laravel\Prompts\text;

use Doctrine\DBAL\Types\Type;
use Illuminate\Console\Concerns\CreatesMatchingTest;
use Illuminate\Console\Concerns\PromptsForMissingInput;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\ModelMakeCommand as BaseModelMakeCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laraplate\Core\Console\Concerns\HasBenchmark;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Exceptions\ModuleNotWritableException;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Support\ModuleWriteGuard;
use Override;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 */
final class ModelMakeCommand extends BaseModelMakeCommand
{
    use HasBenchmark;
    use PromptsForMissingInput;

    #[Override]
    protected $description = 'Create or modify an Eloquent model class <fg=green>(⚡ Laraplate\Core)</fg=green>';

    private bool $isNewClass = false;

    /**
     * @var list<class-string<Model>>
     */
    private array $availableClasses = [];

    /**
     * @var array<string,array<string,string>>
     */
    private array $availableTypes = [
        'Main Types' => [
            'string' => 'string',
            'text' => 'string',
            'boolean' => 'int',
            'integer' => 'int',
            // 'smallint' => 'int',
            // 'bigint' => 'int',
            'float' => 'float',
            'double' => 'float',
            'encrypted' => 'string',
        ],
        'Array/Object Types' => [
            'array' => 'array',
            // 'simple_array',
            'json' => 'array',
            'object' => 'object',
            // 'binary',
            'blob' => 'string',
        ],
        'Date/Time Types' => [
            'datetime' => 'datetime',
            // 'datetimetz',
            'date' => 'datetime',
            /*'time',
            'dateinterval'*/
            'timestamp' => 'datetime',
        ],
        'Other Types' => [/* 'ascii_string', 'decimal', 'guid' */],
        'Relationships/Associations' => [
            'relation' => 'relation',
            'relation\ManyToOne' => 'belongsTo',
            'relation\OneToMany' => 'hasMany',
            'relation\ManyToMany' => 'belongsToMany',
            'relation\OneToOne' => 'hasOne',
        ],
    ];

    /**
     * @throws ReflectionException
     * @throws FileNotFoundException
     */
    #[Override]
    public function handle(): void
    {
        $name = Str::studly($this->getNameInput());
        $table_name = Str::plural(Str::snake($name));

        if ($this->isReservedName($name)) {
            $this->error('The name ' . $name . ' is reserved by PHP.');

            return;
        }

        // @codeCoverageIgnoreStart
        // Orchestration is covered by targeted tests on private helpers via reflection; full end-to-end handle() would require brittle prompt scripting.
        /** @var class-string $name */
        $name = $this->qualifyClass($name);
        $path = $this->getPath($name);
        resolve(ModuleWriteGuard::class)->assertWritable($path);

        $bypass_interaction = false;

        $this->isNewClass = ! in_array($this->getNameInput(), $this->availableClasses, true);

        if ($this->isNewClass) {
            $this->makeDirectory($path);

            $class_code = $this->sortImports($this->buildClass($name));
            $class_code = $this->addDefaultSections($name, $class_code);

            $default_connection = config('database.default');
            $schema = DB::connection(is_string($default_connection) ? $default_connection : null)->getSchemaBuilder();

            if ($schema->hasTable($table_name)) {
                $this->info('An unmapped table with the same name was found in the schema');

                if (confirm(sprintf("Would you like to automatically map '%s' table?", $table_name))) {
                    $all_types = array_merge(...array_values($this->availableTypes));

                    $class = DynamicEntity::resolve($table_name);

                    foreach ($class->getFillable() as $fillable) {
                        /** @var string $class_code */
                        $class_code = $this->addPropertyIntoFillable($class_code, $fillable);
                    }

                    $casts = $class->getCasts();

                    foreach ($casts as $property => $cast) {
                        $class_code = $this->addPropertyIntoCasts($class_code, $property, $cast);
                    }

                    foreach ($class->getHidden() as $hidden) {
                        /** @var string $class_code */
                        $class_code = $this->addPropertyIntoHidden($class_code, $hidden);
                    }

                    $found_rules = [];

                    if (method_exists($class, 'getRules')) {
                        $rules = (new ReflectionMethod($class, 'getRules'))->invoke($class);

                        if (is_array($rules)) {
                            foreach ($rules as $property => $rule) {
                                if (is_string($property)) {
                                    $found_rules[$property] = $rule;
                                }
                            }
                        }
                    }

                    foreach ($class->getAppends() as $append) {
                        $type = $casts[$append] ?? 'text';
                        $nullable = ! isset($found_rules[$append])
                            || ((is_string($found_rules[$append]) ? Str::contains($found_rules[$append], 'required') : (is_array($found_rules[$append]) && in_array('required', $found_rules[$append], true))));
                        $method_subfix = Str::studly($append) . 'Attribute';

                        if (method_exists($class, 'get' . $method_subfix)) {
                            $getter = new ReflectionMethod($class, 'get' . $method_subfix);
                            $type = $this->normalizeReflectionType($getter->getReturnType());
                        } elseif (method_exists($class, 'set' . $method_subfix)) {
                            $setter = new ReflectionMethod($class, 'set' . $method_subfix);
                            $type = $this->normalizeReflectionType($setter->getReturnType());
                        }

                        $class_code = $this->addPropertyIntoAccessorsMutators($class_code, $append, $type, $nullable, $all_types);
                    }

                    $bypass_interaction = true;
                }
            }

            $this->files->put($path, $class_code);

            $info = $this->type;

            if (class_exists($name) && class_uses_trait($name, CreatesMatchingTest::class) && $this->handleTestCreation($path)) {
                $info .= ' and test';
            }

            $this->info(sprintf('%s [%s] created successfully.', $info, $path));
            $this->newLine();
        } else {
            $class_code = $this->files->get($path);
        }

        if (! $bypass_interaction) {
            $this->proceedWithModelAttributes($name, $class_code, $path);
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * @return list<class-string<Model>>
     */
    #[Override]
    protected function possibleModels(): array
    {
        return models(false);
    }

    #[Override]
    /**
     * @param  string  $name
     */
    protected function qualifyClass($name): string // @pest-ignore-type
    {
        $name = mb_ltrim($name, '\\/');

        $name = str_replace('/', '\\', $name);

        $rootNamespace = $this->rootNamespace();

        if (Str::startsWith($name, $rootNamespace) || $this->moduleOfModel($name) !== null) {
            return $name;
        }

        return $this->qualifyClass(
            $this->getDefaultNamespace(mb_trim($rootNamespace, '\\')) . '\\' . $name,
        );
    }

    #[Override]
    /**
     * @param  array|string  $name
     */
    protected function getPath($name): string // @pest-ignore-type
    {
        $name = Str::replaceFirst($this->rootNamespace(), '', $name);
        $path_suffix = Str::after($name, 'Models\\');
        $module = $this->moduleOfModel($name);
        $module_model_path = $this->getModulesModelPath();

        return ($module !== null
            ? module_path($module) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $module_model_path)
            : $this->laravel->make('path')) . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $path_suffix) . '.php';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->availableClasses = $this->possibleModels();

        try {
            return parent::execute($input, $output);
        } catch (Throwable $exception) {
            // The guard throws from inside handle(), which the parent's execute() declares nothing about.
            if (! $exception instanceof ModuleNotWritableException) {
                throw $exception;
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    #[Override]
    protected function promptForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        $this->availableClasses = $this->possibleModels();

        $prompted = collect($this->getDefinition()->getArguments())
            ->filter(fn (\Symfony\Component\Console\Input\InputArgument $argument): bool => $argument->isRequired() && is_null($input->getArgument($argument->getName())))
            ->filter(fn (\Symfony\Component\Console\Input\InputArgument $argument): bool => $argument->getName() !== 'command')
            ->each(function (\Symfony\Component\Console\Input\InputArgument $argument) use ($input): void {
                $prompt = $this->promptForMissingArgumentsUsing()[$argument->getName()] ?? 'What is ' . lcfirst((string) $argument->getDescription()) . '?';
                $question = is_string($prompt) ? $prompt : 'What is ' . lcfirst((string) $argument->getDescription()) . '?';
                $arg_name = $argument->getName();

                $cb = $arg_name === 'name'
                    ? $this->askPersistentlyWithCompletion($question, $this->availableClasses)
                    : text($question, required: true); // @codeCoverageIgnore
                $input->setArgument($arg_name, $cb);
            })
            ->isNotEmpty();

        if ($prompted) {
            $this->afterPromptingForMissingArguments($input, $output);
        }
    }

    #[Override]
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        $this->isNewClass = ! in_array($this->getNameInput(), $this->availableClasses, true);

        if (! $this->isNewClass) {
            $this->info(sprintf('%s already exists.', $this->qualifyClass($this->getNameInput())));
        }

        if ($this->isReservedName($this->getNameInput()) || $this->didReceiveOptions($input)) {
            return;
        }

        collect(
            multiselect(
                'Would you like any of the following?',
                [
                    'all',
                    'factory',
                    'form requests',
                    'migration',
                    'policy',
                    'resource controller',
                    'seed',
                ],
                default: $this->isNewClass ? ['migration'] : [],
            ),
        )
            ->map(static fn (mixed $option): string => match ((string) $option) {
                'resource controller' => 'resource',
                'form requests' => 'requests',
                default => (string) $option,
            })
            ->each(function (string $option) use ($input): void {
                /** @var string $option */
                $input->setOption($option, true);
            });
    }

    #[Override]
    protected function createMigration(): void
    {
        /** @var string $name */
        $name = $this->argument('name');
        $table = Str::snake(Str::pluralStudly(class_basename($name)));

        if ($this->option('pivot')) {
            $table = Str::singular($table);
        }

        $this->call('make:migration', [
            'name' => ($this->isNewClass ? 'create' : 'update') . sprintf('_%s_table', $table),
            ($this->isNewClass ? '--create' : '--update') => $table,
            '--fullpath' => true,
        ]);
    }

    /**
     * The installed module whose namespace contains the class, or null for an application class.
     */
    private function moduleOfModel(string $name): ?string
    {
        return resolve(IModuleNamespaceResolver::class)->moduleOfClass($name);
    }

    private function getModulesModelPath(): string
    {
        $path = config('modules.paths.generator.model.path');

        return is_string($path) && $path !== '' ? $path : 'app/Models';
    }

    /**
     * @param  array<int, string>  $array
     */
    private function array_last(string $needle, array $array): int|false
    {
        $reversed_array = array_reverse($array);

        /** @var int|false $pos */
        $pos = array_search($needle, $reversed_array, true);

        if ($pos === false) {
            return false;
        }

        return count($array) - $pos - 1;
    }

    private function addDefaultSections(string $className, string $classCode): string
    {
        $short_name = $this->stripModelsNamespace($className);

        /** @var int $pos */
        $pos = Str::position($classCode, 'class ' . $short_name);

        /** @var string $classCode */
        $classCode = $this->replaceInCode($classCode, "/**\n */\n", $pos);

        $injected_class_code = explode("\n", $classCode);

        /**
         * end of class index.
         *
         * @var int $eoc_idx
         */
        $eoc_idx = $this->array_last('}', $injected_class_code);
        $table_name = Str::plural(Str::snake($short_name));
        $default_comments = <<<EOL

            #region [ATTRIBUTES]
            public \$connection = 'default';
            public \$table = '{$table_name}';

            protected \$fillable = [
            ];

            protected function casts()
            {
                return [
                ];
            }

            protected \$hidden = [
            ];

            protected \$appends = [
            ];

            public \$rules = [
                'create' => [],
                'update' => [],
                'always' => [],
            ];
            #endregion

            // public function __construct() {
            //     parent::__construct();
            // }

            #region [SCOPES]
            #endregion

            #region [ACCESSORS_MUTATORS]
            #endregion

            #region [RELATIONS]
            #endregion
        EOL;

        array_splice($injected_class_code, $eoc_idx, 0, $default_comments);

        return implode("\n", $injected_class_code);
    }

    private function stripModelsNamespace(string $className): string
    {
        return str_replace('App\\Models\\', '', $className);
    }

    /**
     * @param  class-string  $className
     *
     * @throws ReflectionException
     *
     * @return list<string>
     */
    private function getClassFields(string $className): array
    {
        if (! class_exists($className)) {
            return [];
        }

        $ref = new ReflectionClass($className);
        $temp_instance = $ref->newInstance();
        $already_existent_fields = [];

        if ($ref->hasProperty('fillable')) {
            $prop = $ref->getProperty('fillable');
            $default = $prop->getDefaultValue();

            if (is_array($default)) {
                array_push($already_existent_fields, ...array_values(array_filter($default, is_string(...))));
            }
        }

        if ($ref->hasMethod('casts')) {
            $method = $ref->getMethod('casts');
            $cast_values = $method->invoke($temp_instance);

            if (is_array($cast_values)) {
                $already_existent_fields = array_merge($already_existent_fields, array_keys($cast_values));
            }
        }

        if ($ref->hasProperty('hidden')) {
            $prop = $ref->getProperty('hidden');
            $default = $prop->getDefaultValue();

            if (is_array($default)) {
                $already_existent_fields = array_merge($already_existent_fields, array_values(array_filter($default, is_string(...))));
            }
        }

        if ($ref->hasProperty('attributes')) {
            $prop = $ref->getProperty('attributes');
            $default = $prop->getDefaultValue();

            if (is_array($default)) {
                $already_existent_fields = array_merge($already_existent_fields, array_keys($default));
            }
        }

        if ($ref->hasProperty('appends')) {
            $prop = $ref->getProperty('appends');
            $default = $prop->getDefaultValue();

            if (is_array($default)) {
                $already_existent_fields = array_merge($already_existent_fields, array_values(array_filter($default, is_string(...))));
            }
        }

        return $already_existent_fields;
    }

    private function printRelationsChoiceHelper(string $className, string $fieldName, string $relatedName): string
    {
        $exploded = explode('\\', $className);
        $originalEntityShort = end($exploded);
        $exploded = explode('\\', $relatedName);
        $targetEntityShort = end($exploded);

        $filtered_relation_types = array_filter($this->availableTypes['Relationships/Associations'], static fn (string $type): bool => $type !== 'relation');

        $rows = new Collection();

        foreach (array_keys($filtered_relation_types) as $key) {
            $message = match (Str::replace('relation\\', '', $key)) {
                'ManyToOne' => "Each <comment>%s</comment> relates to (has) <info>one</info> <comment>%s</comment>.\nEach <comment>%s</comment> can relate to (can have) <info>many</info> <comment>%s</comment> objects.",
                'OneToMany' => "Each <comment>%s</comment> can relate to (can have) <info>many</info> <comment>%s</comment> objects.\nEach <comment>%s</comment> relates to (has) <info>one</info> <comment>%s</comment>.",
                'OneToOne' => "Each <comment>%s</comment> relates to (has) exactly <info>one</info> <comment>%s</comment>.\nEach <comment>%s</comment> also relates to (has) exactly <info>one</info> <comment>%s</comment>.",
                'ManyToMany' => "Each <comment>%s</comment> can relate to (can have) <info>many</info> <comment>%s</comment> objects.\nEach <comment>%s</comment> can also relate to (can also have) <info>many</info> <comment>%s</comment> objects.",
                default => '',
            };

            $key = Str::replace('relation\\', '', $key);
            $rows->add([$key, sprintf($message, $originalEntityShort, $targetEntityShort, $targetEntityShort, $originalEntityShort)]);
        }

        /** @psalm-suppress InvalidArgument */
        table(['Type', 'Description'], $rows);

        return $this->askPersistentlyWithCompletion(sprintf('"%s" relation type:', $fieldName), array_keys($filtered_relation_types));
    }

    private function handleRelationDetailsChoice(string $className, string $fieldName, string &$fieldType): string
    {
        $related_class = $this->askPersistentlyWithCompletion('What class should this entity be related to?', $this->availableClasses);

        if ($fieldType === 'relation') {
            $fieldType = $this->printRelationsChoiceHelper($className, $fieldName, $related_class);
        }

        return Str::replace('relation\\', '', $related_class);
    }

    private function recognizeDefaultFieldType(string $fieldName): string
    {
        $defaultType = 'string';

        $suffix = mb_substr($fieldName, -3);

        if ($suffix === '_at') {
            $defaultType = 'datetime';
        } elseif ($suffix === '_id') {
            $defaultType = 'integer';
        } elseif (str_starts_with($fieldName, 'is_') || str_starts_with($fieldName, 'has_')) {
            $defaultType = 'boolean';
        } elseif ($fieldName === 'uuid') {
            $defaultType = Type::hasType('uuid') ? 'uuid' : 'guid';
        } elseif ($fieldName === 'guid') {
            $defaultType = 'guid';
        }

        return $defaultType;
    }

    private function getCodeTypeFromCast(string $fieldType): string
    {
        $all_types = array_merge(...array_values($this->availableTypes));
        $cast_type = $all_types[$fieldType] ?? null;

        return $cast_type ?: '';
    }

    private function injectCodeAtTheEnd(string $classCode, string $codeSnippet): string
    {
        return Str::replaceLast('}', $codeSnippet . "\n\n}", $classCode);
    }

    private function addNewPropertyAnnotation(string $className, string $classCode, string $fieldName, string $fieldType, bool $fieldNullable): string
    {
        $class_search = 'class ' . $this->stripModelsNamespace($className);
        $class_pos = Str::position($classCode, $class_search);

        if ($class_pos === false) {
            return $classCode;
        }

        $property_annotation = sprintf("\n * @property %s $%s\n", $this->getCodeTypeFromCast($fieldType) . ($fieldNullable ? '|null' : ''), $fieldName);
        $doc_close_pos = Str::position($classCode, ' */', $class_pos - 20);

        if ($doc_close_pos !== false) {
            return $this->replaceInCode($classCode, $property_annotation, $doc_close_pos);
        }

        return $this->replaceInCode($classCode, "/**\n{$property_annotation} */\n", $class_pos);
    }

    private function addPropertyIntoFillable(string $classCode, string $fieldName): string
    {
        $search = 'protected $fillable = [';
        $pos = Str::position($classCode, $search);

        if ($pos !== false) {
            $needs_newline = $classCode[$pos + mb_strlen($search)] === ']';

            /** @var int $pos */
            $pos = Str::position($classCode, '];', $pos);
            $classCode = $this->replaceInCode($classCode, sprintf("%s\t'%s',\n\t", $needs_newline ? "\n" : '', $fieldName), $pos);
        }

        return $classCode;
    }

    private function addPropertyIntoHidden(string $classCode, string $fieldName): string
    {
        $search = 'protected $hidden = [';
        $pos = Str::position($classCode, $search);

        if ($pos !== false) {
            $needs_newline = $classCode[$pos + mb_strlen($search)] === ']';
            $closing_pos = Str::position($classCode, '];', $pos);

            if ($closing_pos === false) {
                return $classCode;
            }

            $classCode = $this->replaceInCode(
                $classCode,
                sprintf("%s\t'%s',\n\t", $needs_newline ? "\n" : '', $fieldName),
                $closing_pos,
            );
        }

        return $classCode;
    }

    private function addPropertyIntoCasts(string $classCode, string $fieldName, string $fieldType): string
    {
        $search = 'protected $casts = [';
        $pos = Str::position($classCode, $search);

        if ($pos !== false) {
            $needs_newline = $classCode[$pos + mb_strlen($search)] === ']';
            $closing_pos = Str::position($classCode, '];', $pos);

            if ($closing_pos === false) {
                return $classCode;
            }

            return $this->replaceInCode(
                $classCode,
                sprintf("%s\t'%s' => '%s',\n\t", $needs_newline ? "\n" : '', $fieldName, $fieldType),
                $closing_pos,
            );
        }

        return $this->injectCodeAtTheEnd($classCode, sprintf("\n%s\n\t\t'%s' => '%s',\n\t];", $search, $fieldName, $fieldType));
    }

    private function addPropertyIntoValidations(string $classCode, string $fieldName, string $fieldType, bool $fieldNullable): string
    {
        $search = 'public $rules = [';
        $pos = Str::position($classCode, $search);

        if ($pos !== false) {
            $needs_newline = $classCode[$pos + mb_strlen($search)] === ']';

            if ($needs_newline) {
                $classCode = str_replace('public $rules = [];', 'public \$rules = [
                \'create\' => [],
                \'update\' => [],
                \'always\' => [],
            ];', $classCode);
            }

            /** @var int $pos */
            $pos = Str::position($classCode, "'always' => [", $pos);
            $needs_newline = $classCode[$pos + mb_strlen("'always' => [")] === ']';
            $closing_pos = Str::position($classCode, '];', $pos);

            if ($closing_pos === false) {
                return $classCode;
            }

            return $this->replaceInCode(
                $classCode,
                sprintf("%s\t'%s' => '%s%s',\n\t", $needs_newline ? "\n" : '', $fieldName, Str::startsWith($fieldType, 'date') ? 'date' : $fieldType, $fieldNullable ? '' : '|required'),
                $closing_pos,
            );
        }

        return $this->injectCodeAtTheEnd($classCode, sprintf("\n%s\n\t\t'%s' => '%s%s',\n\t];", $search, $fieldName, $fieldType, $fieldNullable ? '' : '|required'));
    }

    private function injectImportClass(string &$classCode, string $importName): bool
    {
        $added_import = false;
        $search = sprintf('use %s;', $importName);
        $relation_import_pos = Str::position($classCode, $search);

        if ($relation_import_pos === false) {
            $relation_import_pos = Str::position($classCode, 'use ');

            if ($relation_import_pos !== false) {
                $classCode = $this->replaceInCode($classCode, $search . "\n", $relation_import_pos);
                $classCode = $this->sortImports($classCode);
                $added_import = true;
            }
        } else {
            $added_import = true;
        }

        return $added_import;
    }

    /**
     * @param  array<string, string>  $allTypes
     */
    private function addPropertyIntoAccessorsMutators(string $classCode, string $fieldName, string $fieldType, bool $fieldNullable, array $allTypes): string
    {
        if (! $fieldNullable) {
            $search = '#region [ACCESSORS_MUTATORS]';
            $pos = Str::position($classCode, $search);
            $field_real_type = $allTypes[$fieldType] ?? 'mixed';
            $method_name = Str::studly($fieldName);

            if ($field_real_type === 'datetime') {
                $imported_carbon_class = $this->injectImportClass($classCode, Carbon::class);

                if (! $imported_carbon_class) {
                    $field_real_type = Carbon::class;
                } else {
                    $field_real_type = 'Carbon';
                }
            }

            $snippet = <<<EOL

                public function set{$method_name}Attribute({$field_real_type} \${$fieldName})
                {
                    \$this->{$fieldName} = \${$fieldName};
                }

            EOL;

            if ($pos !== false) {
                /** @var int $pos */
                $pos = Str::position($classCode, '#endregion', $pos);

                $classCode = $this->replaceInCode($classCode, $snippet, $pos);
            } else {
                $classCode = $this->injectCodeAtTheEnd($classCode, $snippet);
            }
        }

        return $classCode;
    }

    /**
     * @param  class-string  $className
     * @param  array<string, string>  $allTypes
     */
    private function updateClassWithNewProperty(string $className, string $classCode, string $classPath, string $fieldName, string $fieldType, bool $fieldNullable, array $allTypes): string
    {
        /** @var string $classCode */
        $classCode = $this->addPropertyIntoFillable($classCode, $fieldName);
        $classCode = $this->addPropertyIntoCasts($classCode, $fieldName, $fieldType);
        $classCode = $this->addPropertyIntoValidations($classCode, $fieldName, $fieldType, $fieldNullable);
        $classCode = $this->addPropertyIntoAccessorsMutators($classCode, $fieldName, $fieldType, $fieldNullable, $allTypes);

        /** @var string $classCode */
        $classCode = $this->addNewPropertyAnnotation($className, $classCode, $fieldName, $fieldType, $fieldNullable);

        $this->files->put($classPath, $classCode);

        return $classCode;
    }

    private function getReversedRelationType(string $relation_type): ?string
    {
        $normalized = Str::replace('relation\\', '', $relation_type);

        return match ($normalized) {
            'ManyToOne' => 'OneToMany',
            'OneToMany' => 'ManyToOne',
            'OneToOne' => 'OneToOne',
            'ManyToMany' => 'ManyToMany',
            default => null,
        };
    }

    private function proposeInverseName(string $class, string $relation): ?string
    {
        return match ($relation) {
            'ManyToOne', 'OneToOne' => Str::snake(Str::plural($class)),
            'OneToMany', 'ManyToMany' => Str::snake(Str::singular($class)),
            default => null,
        };
    }

    /**
     * @param  class-string  $fullRelatedClass
     */
    private function handleAskInverseRelation(string $className, string $relatedClass, string $fullRelatedClass, string $relationType): void
    {
        $short_class = $this->stripModelsNamespace($className);
        $create_reverse_relation = $this->confirm(sprintf('Do you want to create a method into class %s to access %s?', $relatedClass, $short_class), true);

        if (! $create_reverse_relation) {
            return;
        }

        $reversed_relation = $this->getReversedRelationType($relationType);

        if (in_array($reversed_relation, [null, '', '0'], true)) {
            return;
        }

        $proposed_name = $this->proposeInverseName($short_class, $reversed_relation);

        if (in_array($proposed_name, [null, '', '0'], true)) {
            return;
        }

        $inverted_relation_name = text(sprintf('What is the name of the reversed relation? [%s]', $proposed_name), default: $proposed_name);
        $related_path = $this->getPath($fullRelatedClass);
        $related_code = $this->files->get($related_path);
        $this->updateClassWithNewRelation($relatedClass, $related_code, $related_path, $inverted_relation_name, $reversed_relation, $className, true);
    }

    private function updateClassWithNewRelation(string $className, string $classCode, string $classPath, string $relationName, string $relationType, string $relatedClass, bool $isInversed = false): string
    {
        $added_relation_import = $this->injectImportClass($classCode, \Illuminate\Database\Eloquent\Relations\Relation::class);
        $full_related_class = $this->qualifyModel($relatedClass);
        $added_model_import = $this->injectImportClass($classCode, $full_related_class);

        $associations = $this->availableTypes['Relationships/Associations'];
        $resolved_relation_type = $relationType;

        if (! isset($associations[$resolved_relation_type])) {
            $candidate = 'relation\\' . Str::replace('relation\\', '', $relationType);

            if (isset($associations[$candidate])) {
                $resolved_relation_type = $candidate;
            }
        }

        $relation_method = $associations[$resolved_relation_type];
        $class_relation_import = $added_relation_import ? 'Relation' : \Illuminate\Database\Eloquent\Relations\Relation::class;
        $class_model_import = $added_model_import ? $relatedClass : $full_related_class;
        $snippet = <<<EOL

                //{$resolved_relation_type}
                public function {$relationName}(): {$class_relation_import}
                {
                    return \$this->{$relation_method}({$class_model_import}::class);
                }

        EOL;

        $search = '#region [RELATIONS]';
        $pos = Str::position($classCode, $search);

        if ($pos !== false) {
            /** @var int $pos */
            $pos = Str::position($classCode, '#endregion', $pos);

            /** @var string $classCode */
            $classCode = $this->replaceInCode($classCode, $snippet, $pos);
        } else {
            $classCode = $this->injectCodeAtTheEnd($classCode, $snippet);
        }

        $this->files->put($classPath, $classCode);

        // reverse relation
        if (! $isInversed) {
            $this->handleAskInverseRelation($className, $relatedClass, $full_related_class, $relationType);
        }

        return $classCode;
    }

    /**
     * @param  array<int,string>  $newFields
     * @param  array<int,string>  $alreadyExistentFields
     */
    private function validateNewPropertyNameInput(string $fieldName, array $newFields, array $alreadyExistentFields): ?string
    {
        $normalized = Str::snake(mb_trim($fieldName));

        if (in_array($normalized, $newFields, true) || in_array($normalized, $alreadyExistentFields, true)) {
            return sprintf('The "%s" property already exists.', $normalized);
        }

        return null;
    }

    /**
     * @param  array<int, string>  $allInputTypes
     */
    private function validateFieldTypeInput(string $value, array $allInputTypes): ?string
    {
        return in_array($value, $allInputTypes, true) ? null : sprintf('Invalid type "%s"', $value);
    }

    /**
     * @param  array<int,string>  $newFields
     * @param  array<int,string>  $alreadyExistentFields
     */
    private function askForPropertyName(array $newFields, array $alreadyExistentFields): string|false
    {
        $field_name = text(
            ($newFields === [] ? '' : 'Add another property? ') . 'New property name',
            validate: fn (string $field_name): ?string => $this->validateNewPropertyNameInput($field_name, $newFields, $alreadyExistentFields),
            hint: 'press <return> to stop adding fields',
        );

        return $field_name !== '' && $field_name !== '0' ? Str::snake(mb_trim($field_name)) : false;
    }

    /**
     * @param  class-string  $className
     */
    private function proceedWithModelAttributes(string $className, string $classCode, string $classPath): void
    {
        $all_types = array_merge(...array_values($this->availableTypes));
        $all_input_types = array_keys($all_types);

        $this->line("Let's add some new fields!");
        $this->line('You can always add more fields later manually or by re-running this command.');
        $this->newLine();

        $already_existent_fields = $this->getClassFields($className);
        $fields = [];

        while (true) {
            // NAME
            $field_name = $this->askForPropertyName($fields, $already_existent_fields);

            if ($field_name === false) {
                break;
            }

            // TYPE
            $default_type = $this->recognizeDefaultFieldType($field_name);

            $field_type = suggest(
                sprintf('"%s" field type [%s]:', $field_name, $default_type),
                $all_input_types,
                placeholder: $default_type,
                validate: fn (string $value): ?string => $this->validateFieldTypeInput($value, $all_input_types),
            );

            if (array_key_exists($field_type, $this->availableTypes['Relationships/Associations'])) {
                $related_class = $this->handleRelationDetailsChoice($className, $field_name, $field_type);

                throw_if($related_class === '' || $related_class === '0', InvalidArgumentException::class, 'Missing related class attribute');

                $classCode = $this->updateClassWithNewRelation($className, $classCode, $classPath, $field_name, $field_type, $related_class);
            } else {
                // REQUIRED
                $field_nullable = confirm(sprintf('Is "%s" nullable:', $field_name), true);
                $classCode = $this->updateClassWithNewProperty($className, $classCode, $classPath, $field_name, $field_type, $field_nullable, $all_types);
                $already_existent_fields[] = $field_name;
            }

            $this->info(sprintf('Model %s updated.', $className));

            $this->newLine();
        }
    }

    /**
     * @param  array<int,string>  $choices
     */
    private function askPersistentlyWithCompletion(string $question, array $choices): string
    {
        return suggest(
            $question,
            fn (string $value): array => array_filter($choices, fn (string $name): bool => Str::contains($name, $value, ignoreCase: true)),
            required: true,
        );
    }

    private function replaceInCode(string $classCode, string $replace, int $offset, int $length = 0): string
    {
        $result = Str::substrReplace($classCode, $replace, $offset, $length);

        return is_string($result) ? $result : $classCode;
    }

    private function normalizeReflectionType(?ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $union_type) {
                if ($union_type instanceof ReflectionNamedType && ! $union_type->isBuiltin()) {
                    return $union_type->getName();
                }
            }

            foreach ($type->getTypes() as $union_type) {
                if ($union_type instanceof ReflectionNamedType && $union_type->isBuiltin() && $union_type->getName() !== 'null') {
                    return $union_type->getName();
                }
            }
        }

        return 'text';
    }
}
