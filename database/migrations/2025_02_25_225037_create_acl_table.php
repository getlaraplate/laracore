<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $acls_table = CoreTables::Acls->value;
        Schema::create($acls_table, function (Blueprint $table) use ($acls_table): void {
            $table->id();
            $table->foreignId('permission_id')->constrained(CoreTables::Permissions->value, 'id', "{$acls_table}_permission_id_FK")->onDelete('cascade')->comment('The permission id of the acl');
            $table->foreignId('role_id')->nullable()->constrained(CoreTables::Roles->value, 'id', "{$acls_table}_role_id_FK")->onDelete('cascade')->comment('When set, the ACL applies only to this role (paired with permission_id); null applies to every role holding the permission');
            $table->string('description')->nullable()->comment('The description of the acl');
            $table->json('filters')->nullable()->comment('The filters of the acl');
            $table->json('sort')->nullable()->comment('The sort of the acl');
            $table->boolean('unrestricted')
                ->default(false)
                ->comment('If true, this ACL is transparent and does not contribute filters to the query');
            $table->unsignedSmallInteger('priority')
                ->default(0)
                ->comment('Higher priority ACLs are evaluated first (for conflict resolution)');
            $table->boolean('is_active')
                ->default(true)
                ->comment('If false, this ACL is ignored (allows temporary disable)');

            $table->index(['permission_id', 'deleted_at'], "{$acls_table}_permissions_IDX");
            $table->index(['permission_id', 'is_active', 'deleted_at'], "{$acls_table}_active_IDX");
            $table->index(['permission_id', 'role_id', 'is_active', 'deleted_at'], "{$acls_table}_role_active_IDX");
            MigrateUtils::prefixIndex($table, 'role_id');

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
        Schema::dropIfExists(CoreTables::Acls->value);
    }
};
