<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\AddedColumns;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Database\UsersTableColumns;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Models\Concerns\HasValidity;
use Laravel\Fortify\Fortify;

return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $users_table = CoreTables::Users->value;
        $connection = Schema::getConnection();

        // The table of an existing application may have some of these columns already, Fortify's two-factor ones
        // among them: each one with a compatible type is kept as it is, and any other stops the migration here,
        // before it changes anything. The install preflight refuses such a table first.
        $conflicts = UsersTableColumns::conflicts($connection->getSchemaBuilder(), $users_table);

        if ($conflicts !== []) {
            throw new RuntimeException(implode(' ', $conflicts));
        }

        $existing = UsersTableColumns::existing($connection->getSchemaBuilder(), $users_table);
        $adds = static fn (string $column): bool => ! array_key_exists($column, $existing);

        // Each column this run adds is claimed before it is added, so that down() drops it and only it: the columns
        // the application had keep their data through a rollback. A nullable username of the application, which the
        // backfill makes required, is recorded too, so that down() makes it nullable again.
        $added_columns = new AddedColumns($connection);
        $claimed = $added_columns->claim($users_table, $this->columns(Fortify::confirmsTwoFactorAuthentication()));

        if (! in_array('username', $claimed, true) && $this->usernameIsNullable($connection, $users_table)) {
            $added_columns->recordRequired($users_table, 'username');
        }

        // The table of an existing application already has rows: the username is added nullable, filled from the
        // names and only then made required and unique, in steps a rerun completes. On Db2 for LUW the REORG that
        // follows the NOT NULL commits everything done so far, so a failure after it leaves the claims, the column
        // and the backfill in place, and the rerun goes on from there.
        new UsernameBackfill($connection)->complete($users_table);

        // SQLite adds a column to a table with rows only without a STORED expression and without a non-constant
        // default, which is_deleted and valid_from have. On such a table they are added first in a shape it accepts,
        // so MigrateUtils::timestamps() below finds them and skips them, and they get their final shape afterwards
        // through a rebuild of the table. An empty table, the fresh install, takes the same SQL as always.
        $sqlite_with_rows = $connection->getDriverName() === 'sqlite' && $connection->table($users_table)->exists();

        if ($sqlite_with_rows) {
            $this->addSqliteDeferredColumns($users_table);
        }

        Schema::table($users_table, function (Blueprint $table) use ($users_table, $adds): void {
            if ($adds('lang')) {
                $table->string('lang')->nullable(true)->comment('The language of the user');
            }

            if ($adds('timezone')) {
                $table->string('timezone')->nullable(true)->comment('The IANA timezone of the user, for example Europe/Rome');
            }

            if ($adds('last_login_at')) {
                $table->datetime('last_login_at')->nullable(true)->comment('The last login date of the user');
            }

            if ($adds('license_id')) {
                $table->foreignId('license_id')->nullable()->comment('The license assigned to the user');
            }

            if ($adds('two_factor_secret')) {
                $table->text('two_factor_secret')->after('password')->nullable()->comment('The two factor secret of the user');
            }

            if ($adds('two_factor_recovery_codes')) {
                $table->text('two_factor_recovery_codes')->nullable()->comment('The two factor recovery codes of the user');
            }

            if (Fortify::confirmsTwoFactorAuthentication() && $adds('two_factor_confirmed_at')) {
                $table->timestamp('two_factor_confirmed_at')->after('two_factor_recovery_codes')->nullable()->comment('The two factor confirmed date of the user');
            }

            if ($adds('is_first_login')) {
                $table->boolean('is_first_login')->default(true)->comment('Whether the account still needs the first-login onboarding flow');
            }

            if ($adds('preferences')) {
                $table->json('preferences')->nullable()->comment('Server-persisted UI preferences (theme, density, layout) synced from the SPA');
            }

            if ($adds('is_service_account')) {
                $table->boolean('is_service_account')->default(false)->comment('Whether the account is non-interactive: it has no usable password, never signs in and authenticates with API tokens only');
            }

            if ($adds('social_id')) {
                $table->string('social_id')->nullable()->comment('The id of the user at the social login provider');
            }

            if ($adds('social_service')) {
                $table->string('social_service')->nullable()->comment('The social login provider the user signed in with');
            }

            if ($adds('social_token')) {
                $table->text('social_token')->nullable()->comment('The access token of the social login, encrypted');
            }

            if ($adds('social_refresh_token')) {
                $table->text('social_refresh_token')->nullable()->comment('The refresh token of the social login, encrypted');
            }

            if ($adds('social_token_secret')) {
                $table->text('social_token_secret')->nullable()->comment('The token secret of an OAuth 1 social login, encrypted');
            }

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
                hasLocks: true,
                hasValidity: true,
            );

            // The keys go only on the columns this migration added: an existing column keeps the indexes it has.
            if ($adds('license_id')) {
                $table->foreign('license_id', "{$users_table}_licenses_FK")->references('id')->on(CoreTables::Licenses->value)->nullOnDelete();
                MigrateUtils::prefixIndex($table, 'license_id');
            }

            if ($adds('social_id')) {
                $table->index('social_id', "{$users_table}_social_id_IDX");
            }
        });

        // Only a valid_from this run or an interrupted one added is filled: one of the application keeps its values.
        if ($sqlite_with_rows) {
            $this->completeSqliteDeferredColumns($users_table);
        } elseif (in_array(HasValidity::validFromKey(), $claimed, true)) {
            $this->fillValidFromCreation($connection, $users_table);
        }
    }

    /**
     * Reverse the migrations: drops the columns up() added, with the keys it gave them, and keeps every column the
     * application had before, with its data.
     */
    public function down(): void
    {
        $users_table = CoreTables::Users->value;
        $connection = Schema::getConnection();
        $added_columns = new AddedColumns($connection);

        $claimed = $added_columns->claimed($users_table);
        $present = array_map(mb_strtolower(...), Schema::getColumnListing($users_table));
        $is_present = static fn (string $column): bool => in_array(mb_strtolower($column), $present, true);

        $made_required = $added_columns->madeRequired($users_table);

        if (! $added_columns->recorded($users_table)) {
            // No record: the migration ran before claims were kept, or the database was loaded from a schema dump,
            // which holds no rows. A run that found every column in place recorded the table all the same, so it
            // never comes here and drops nothing. The explicit columns are Laraplate's, since a table that had one
            // could not be migrated before the claims. The soft delete, lock and validity columns were always added
            // only when missing, so an application's own may be among them: they are kept and named in a warning.
            $ours = array_values(array_filter(['username', ...array_keys(UsersTableColumns::COLUMNS)], $is_present));
            $kept = array_values(array_filter(
                [...array_diff($this->timestampColumns(), [Model::CREATED_AT, Model::UPDATED_AT]), 'is_locked'],
                $is_present,
            ));

            if ($kept !== []) {
                Log::warning(sprintf(
                    'The rollback of Core\'s users migration kept the %s columns of the "%s" table: nothing records whether Laraplate added them or the application had them. Drop by hand the ones Laraplate added.',
                    implode(', ', $kept),
                    $users_table,
                ));
            }
        } else {
            $ours = array_values(array_filter($claimed ?? [], $is_present));
        }

        $drops = static fn (string $column): bool => in_array($column, $ours, true);

        // The keys go first: a column under a foreign key or an index cannot be dropped on every driver,
        // and the license foreign key would keep the licenses table from being dropped after this.
        // A kept column keeps its keys: up() gave keys only to the columns it added.
        $license_foreign_key = $drops('license_id') && $this->hasLicenseForeignKey($connection, $users_table);
        $license_index = $drops('license_id') && Schema::hasIndex($users_table, MigrateUtils::prefixIndexName($users_table, 'license_id'));
        $social_index = $drops('social_id') && Schema::hasIndex($users_table, "{$users_table}_social_id_IDX");
        $username_unique = Schema::hasIndex($users_table, "{$users_table}_username_UN");

        Schema::table($users_table, function (Blueprint $table) use ($connection, $users_table, $license_foreign_key, $license_index, $social_index, $username_unique): void {
            if ($license_foreign_key) {
                // SQLite drops a foreign key by its columns only; the other drivers need the name it was given.
                $table->dropForeign($connection->getDriverName() === 'sqlite' ? ['license_id'] : "{$users_table}_licenses_FK");
            }

            if ($license_index) {
                MigrateUtils::dropPrefixIndex($table, 'license_id');
            }

            if ($social_index) {
                $table->dropIndex("{$users_table}_social_id_IDX");
            }

            if ($username_unique) {
                $table->dropUnique("{$users_table}_username_UN");
            }
        });

        Schema::table($users_table, function (Blueprint $table) use ($drops, $ours): void {
            $columns = array_values(array_filter(['username', ...array_keys(UsersTableColumns::COLUMNS)], $drops));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }

            MigrateUtils::dropTimestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
                hasLocks: true,
                hasValidity: true,
                only: $ours,
            );
        });

        if (! $drops('username') && $is_present('username') && in_array('username', $made_required, true)) {
            new UsernameBackfill($connection)->makeNullable($users_table);
        }

        $added_columns->forget($users_table);
    }

    /**
     * Every column this migration can add to the users table, the two-factor confirmation time only when Fortify
     * confirms two-factor authentication.
     *
     * @return list<string>
     */
    private function columns(bool $confirmsTwoFactor): array
    {
        $columns = array_keys(UsersTableColumns::COLUMNS);

        if (! $confirmsTwoFactor) {
            $columns = array_values(array_diff($columns, ['two_factor_confirmed_at']));
        }

        return ['username', ...$columns, ...$this->timestampColumns()];
    }

    /**
     * The columns MigrateUtils::timestamps() adds to the users table when they are missing.
     *
     * @return list<string>
     */
    private function timestampColumns(): array
    {
        return MigrateUtils::timestampColumns(hasCreateUpdate: true, hasSoftDelete: true, hasLocks: true, hasValidity: true);
    }

    /**
     * Whether the users table has a username column that accepts null: one of the application, or the one an
     * interrupted run added.
     */
    private function usernameIsNullable(Connection $connection, string $users_table): bool
    {
        foreach ($connection->getSchemaBuilder()->getColumns($users_table) as $column) {
            if (mb_strtolower($column['name']) === 'username') {
                return $column['nullable'];
            }
        }

        return false;
    }

    /**
     * Whether the license foreign key up() adds is on the table: SQLite gives it no name, so it is found by column.
     */
    private function hasLicenseForeignKey(Connection $connection, string $users_table): bool
    {
        foreach ($connection->getSchemaBuilder()->getForeignKeys($users_table) as $foreign_key) {
            if (['license_id'] === array_map(mb_strtolower(...), $foreign_key['columns'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds the soft delete flag as a VIRTUAL column and valid_from nullable, filled with the creation time of each
     * row or, without one, the current time. Each step is skipped when its column exists.
     */
    private function addSqliteDeferredColumns(string $users_table): void
    {
        $valid_from = HasValidity::validFromKey();

        Schema::table($users_table, function (Blueprint $table) use ($users_table, $valid_from): void {
            if (! Schema::hasColumn($users_table, 'deleted_at')) {
                $table->softDeletes();
            }

            if (! Schema::hasColumn($users_table, 'is_deleted')) {
                $table->boolean('is_deleted')->virtualAs(MigrateUtils::IS_DELETED_EXPRESSION)->comment('Whether the entity is deleted');
            }

            if (! Schema::hasColumn($users_table, $valid_from)) {
                $table->datetime($valid_from)->nullable();
            }
        });

        $now = now();

        Schema::getConnection()->table($users_table)
            ->whereNull($valid_from)
            ->select(['id', 'created_at'])
            ->chunkById(500, function (iterable $rows) use ($users_table, $valid_from, $now): void {
                foreach ($rows as $row) {
                    /** @var object{id: int|string, created_at: ?string} $row */
                    Schema::getConnection()->table($users_table)
                        ->where('id', $row->id)
                        ->update([$valid_from => $row->created_at ?? $now]);
                }
            });
    }

    /**
     * Starts the validity of each row that existed before at its creation, as SQLite does in
     * addSqliteDeferredColumns(): the other engines add valid_from required with the current time as default, which
     * every existing row takes. A row without a creation time keeps that time. One portable UPDATE; updated_at is set
     * to itself, so that MySQL's ON UPDATE CURRENT_TIMESTAMP leaves it alone.
     */
    private function fillValidFromCreation(Connection $connection, string $users_table): void
    {
        $grammar = $connection->getQueryGrammar();

        /** @var literal-string $created_at the grammar's quoting of a constant column name */
        $created_at = $grammar->wrap(Model::CREATED_AT);

        /** @var literal-string $updated_at the grammar's quoting of a constant column name */
        $updated_at = $grammar->wrap(Model::UPDATED_AT);

        $connection->table($users_table)->whereNotNull(Model::CREATED_AT)->update([
            HasValidity::validFromKey() => new Expression($created_at),
            Model::UPDATED_AT => new Expression($updated_at),
        ]);
    }

    /**
     * Gives is_deleted and valid_from the shape a fresh install has: the flag STORED and indexed, valid_from required
     * with the current time as default. A change rebuilds the table on SQLite, which is how both are allowed.
     */
    private function completeSqliteDeferredColumns(string $users_table): void
    {
        $valid_from = HasValidity::validFromKey();
        $index = $users_table . '_is_deleted_idx';
        $has_index = Schema::hasIndex($users_table, $index);

        Schema::table($users_table, function (Blueprint $table) use ($valid_from, $index, $has_index): void {
            $table->boolean('is_deleted')->storedAs(MigrateUtils::IS_DELETED_EXPRESSION)->comment('Whether the entity is deleted')->change();
            $table->datetime($valid_from)->nullable(false)->useCurrent()->change();

            if (! $has_index) {
                $table->index('is_deleted', $index);
            }
        });
    }
};
