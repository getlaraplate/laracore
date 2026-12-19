<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $approvals_table = CoreTables::Approvals->value;
        Schema::create($approvals_table, function (Blueprint $table) use ($approvals_table): void {
            $table->id();
            $table->unsignedBigInteger('modification_id')->comment('The id of the modification');
            $table->unsignedBigInteger('approver_id')->comment('The id of the approver');
            $table->string('approver_type')->comment('The type of the approver');
            $table->text('reason')->nullable()->comment('The reason for the approval');
            $table->json('meta')->nullable()->comment('The additional meta data for the approval');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
            );

            $table->foreign(['modification_id'])->references('id')->on(CoreTables::Modifications->value)->cascadeOnDelete();
            $table->index(['approver_id', 'approver_type'], "{$approvals_table}_approverable_IDX");
            $table->unique(['modification_id', 'approver_id', 'approver_type'], 'approvals_actor_vote_uq');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::Approvals->value);
    }
};
