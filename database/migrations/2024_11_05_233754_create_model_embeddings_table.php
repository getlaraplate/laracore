<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Models\ModelEmbedding;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $connection = (new ModelEmbedding)->getConnection();
        $supports_vector = $this->supportsPostgreSQLVector($connection);

        $model_embeddings_table = CoreTables::ModelEmbeddings->value;
        $connection->getSchemaBuilder()->create($model_embeddings_table, function (Blueprint $table) use ($connection, $supports_vector, $model_embeddings_table): void {
            $table->id();
            $table->morphs('model', "{$model_embeddings_table}_embedding_model_IDX");

            if ($supports_vector) {
                $table->vector('embedding')->nullable(false)->comment('The generated embedding of the model; no dimension, so models of different lengths coexist (an index per profile is created on demand)');
            } else {
                $table->json('embedding')->nullable(false)->comment('The generated embedding of the model');
            }

            // Provenance of the vector: which translation it was derived from
            // (null for non-translated models) and which embedding-model profile
            // produced it (enables incremental per-locale re-embed and stale detection).
            $table->string('locale')->nullable()->comment('Translation locale this vector was derived from; null for non-translated models');
            $table->string('model_key')->nullable()->comment('Embedding model profile key that produced this vector');
            $table->index('model_key', "{$model_embeddings_table}_model_key_idx");
            $table->index(['model_type', 'model_id', 'locale'], "{$model_embeddings_table}_model_locale_IDX");
            $table->string('content_hash', 64)->nullable()
                ->comment('SHA-256 of the embedded text; lets indexing skip re-embedding unchanged content');
            // Lookup of an identical text already embedded by the same model, so a duplicated
            // file or caption reuses its vectors instead of calling the embedding service again.
            $table->index(['content_hash', 'model_key'], "{$model_embeddings_table}_content_model_IDX");

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                connection: $connection,
            );
        });

        if ($this->supportsOracleVector($connection)) {
            $this->addOracleVector($connection, $model_embeddings_table);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        (new ModelEmbedding)->getConnection()->getSchemaBuilder()->dropIfExists(CoreTables::ModelEmbeddings->value);
    }

    private function supportsPostgreSQLVector(Connection $connection): bool
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }

        if (! $connection->table('pg_available_extensions')->where('name', 'vector')->exists()) {
            return false;
        }

        $connection->statement('CREATE EXTENSION IF NOT EXISTS vector');

        return $connection->table('pg_extension')->where('extname', 'vector')->exists();
    }

    /**
     * Oracle has the VECTOR type from 23ai. The version is read from the database, not from the
     * `server_version` setting of the connection, which only describes what the grammar may emit.
     */
    private function supportsOracleVector(Connection $connection): bool
    {
        if ($connection->getDriverName() !== 'oracle') {
            return false;
        }

        $version = $connection->scalar("SELECT version FROM product_component_version WHERE product LIKE 'Oracle%' AND ROWNUM = 1");

        return is_string($version) && (int) $version >= 23;
    }

    /**
     * Adds `embedding_vector`, an INVISIBLE `VECTOR` column the database fills from the JSON `embedding`.
     *
     * The application keeps reading and writing `embedding`: PHP's OCI8 fetches a VECTOR as text into a
     * fixed buffer of about 24,600 characters and returns `false` without an error past it, which with
     * ordinary float values is about 1,560 dimensions (1536 still reads, 3072 does not; see
     * https://github.com/php/pecl-database-oci8/issues/51), so an INVISIBLE column keeps it out of
     * `SELECT *`. Writing is not the problem: yajra binds a long string as a CLOB. The trigger keeps the two in step, so SQL such as
     * `VECTOR_DISTANCE(embedding_vector, :query)` can run on every row. No dimension, as on PostgreSQL:
     * models of different lengths coexist. `embedding` is the native JSON type from 21c and a CLOB before;
     * `TO_VECTOR` takes neither in PL/SQL, `JSON_SERIALIZE` turns both into the CLOB it reads.
     *
     * The trigger fires on every update and converts only when `embedding` is among the updated columns:
     * `UPDATE OF` cannot name a LOB or a native JSON column (ORA-25006), and `embedding` is always one of the two,
     * while the `UPDATING('column')` predicate can test either.
     *
     * The column is DDL rather than `$table->vector()->invisible()`: the driver's grammar gates the vector
     * type on the configured `server_version` (11g by default), while this migration reads the version the
     * database reports, so a 23ai database with the default configuration still gets its column.
     */
    private function addOracleVector(Connection $connection, string $table): void
    {
        $grammar = $connection->getQueryGrammar();
        $wrapped_table = $grammar->wrapTable($table);
        $vector = $grammar->wrap('embedding_vector');
        $embedding = $grammar->wrap('embedding');
        $trigger = $grammar->wrap("{$table}_vector_sync");

        $connection->statement("ALTER TABLE {$wrapped_table} ADD ({$vector} VECTOR INVISIBLE)");
        $connection->statement("COMMENT ON COLUMN {$wrapped_table}.{$vector} IS 'The embedding as a native VECTOR, kept in step with embedding by a trigger'");
        $connection->unprepared("CREATE OR REPLACE TRIGGER {$trigger}
            BEFORE INSERT OR UPDATE ON {$wrapped_table} FOR EACH ROW
            BEGIN
                IF INSERTING OR UPDATING({$grammar->quoteString(mb_trim($embedding, '"'))}) THEN
                    SELECT TO_VECTOR(JSON_SERIALIZE(:NEW.{$embedding} RETURNING CLOB)) INTO :NEW.{$vector} FROM DUAL;
                END IF;
            END;");
    }
};
