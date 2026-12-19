<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Inspector\Types\DoctrineTypeEnum;

return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $settings_table = CoreTables::Settings->value;
        Schema::create($settings_table, function (Blueprint $table) use ($settings_table): void {
            $types = [
                DoctrineTypeEnum::Boolean->value,
                DoctrineTypeEnum::Integer->value,
                DoctrineTypeEnum::Float->value,
                DoctrineTypeEnum::String->value,
                DoctrineTypeEnum::Json->value,
                DoctrineTypeEnum::Date->value,
            ];

            $table->id();
            $table->string('name')->nullable(false)->unique("{$settings_table}_name_UN")->comment('The name of the setting');
            $table->json('value')->nullable(false)->comment('The value of the setting');
            $table->boolean('encrypted')->nullable(false)->comment('Is the value encrypted');
            $table->json('choices')->nullable(true)->comment('Constrained available values');
            $table->addColumn('enum', 'type', ['allowed' => $types, 'length' => 20])->comment('The type of the setting');
            $table->string('group_name')->nullable(false)->index("{$settings_table}_group_name_IDX")->comment('The group name of the setting');
            $table->string('description')->nullable(false)->comment('The description of the setting');
            $table->string('module')
                ->nullable(true)
                ->index("{$settings_table}_module_IDX")
                ->comment('Owning module, null when the setting was not written by a seeder');
            $table->boolean('is_internal')
                ->nullable(false)
                ->default(false)
                ->comment('Written by a first-party module seeder');
            $table->boolean('managed')
                ->nullable(false)
                ->default(false)
                ->comment('Value written by a command, read-only in the panel');
            $table->boolean('is_public')
                ->nullable(false)
                ->default(false)
                ->comment('Readable by guests through the settings ACL');
            $table->json('seeded_value')
                ->nullable(true)
                ->comment('Last value written by the seeder; drift is value !== seeded_value');
            $table->string('action_command')
                ->nullable(true)
                ->comment('Artisan command line run from the settings grid, with {attribute} placeholders; seeded only');
            $table->boolean('action_queued')
                ->nullable(false)
                ->default(false)
                ->comment('Queue the action command instead of running it inside the request');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::Settings->value);
    }
};
