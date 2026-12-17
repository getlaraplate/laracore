<?php

declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;

return [
    'name' => 'Core',

    /**
     * Trusted connection overrides for Core models that may be stored outside
     * the application's default database.
     *
     * Frozen: native modules share one schema on one connection. Add no
     * entries. See docs/database-connection-affinity-audit.md.
     *
     * @var array<class-string<Model>, string>
     */
    'model_connections' => [],

    /**
     * Per-minute rate limits for Core-defined job queues (see RouteServiceProvider).
     * `embeddings` throttles calls to the embedding service; keep it low when the
     * service saturates under load, raise it for faster bulk backfills.
     * `indexing_per_worker` caps each worker process (production only); `indexing_global`
     * caps all workers together.
     */
    'queue_rate_limits' => [
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'embeddings' => (int) env('EMBEDDINGS_QUEUE_RATE_PER_MINUTE', 10),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'indexing_per_worker' => (int) env('INDEXING_QUEUE_RATE_PER_MINUTE', 300),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'indexing_global' => (int) env('INDEXING_QUEUE_GLOBAL_RATE_PER_MINUTE', 1200),
    ],

    /**
     * Ceiling for how many models a bulk (scout:import) reindex writes to the
     * search engine per request. The adaptive batcher starts here and shrinks
     * when the engine strains, so this only caps the optimistic batch size.
     */
    // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
    'bulk_index_batch' => (int) env('BULK_INDEX_BATCH', 100),

    /**
     * Slow query log. A query slower than `threshold_ms` milliseconds is written to the `slow_queries` log channel with
     * its SQL (placeholders, never the bindings), a fingerprint of its shape, the binding count, its duration and the
     * route, command or queue it came from. Off by default. The switch is read once when the application boots, so a
     * long-lived worker needs a restart after a change.
     */
    'slow_query_log' => [
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'enabled' => (bool) env('SLOW_QUERY_LOG_ENABLED', false),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'threshold_ms' => (int) env('SLOW_QUERY_LOG_THRESHOLD_MS', 500),
    ],

    /**
     * `db:copy` rebuilds a connection with the migrations and copies into it the rows of the default connection.
     * `skip_tables` are tables whose rows are never copied: the target has its own migration history, and cache,
     * sessions and queues hold nothing worth moving. `chunk` is the rows read and written per round trip.
     */
    'db_copy' => [
        'skip_tables' => ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'],
        'chunk' => 1000,
    ],

    /**
     * Import job settings. `job_timeout_seconds` is the per-attempt timeout of
     * ProcessImportSessionJob; keep it below the `supervisor-imports` timeout
     * (600) and the Redis `retry_after` (REDIS_QUEUE_RETRY_AFTER, 1000). A long
     * import finishes across attempts because the runner resumes from the
     * session's processed row count.
     */
    'import' => [
        'job_timeout_seconds' => 570,
    ],

    /**
     * optimistic locking table column.
     */
    'locking' => [
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'lock_version_column' => env('LOCKIN_LOCK_VERSION_COLUMN', 'lock_version'),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'lock_at_column' => env('LOCKIN_LOCK_AT_COLUMN', 'locked_at'),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'lock_by_column' => env('LOCKIN_LOCK_BY_COLUMN', 'locked_user_id'),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'lock_until_column' => env('LOCKIN_LOCK_UNTIL_COLUMN', 'locked_until'),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'lease_ttl' => (int) env('LOCKING_LEASE_TTL', 900),
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'can_be_unlocked' => explode(',', (string) env('LOCKING_CAN_BE_UNLOCKED', '')),
    ],

    // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
    'force_https' => env('FORCE_HTTPS', false),

    /**
     * Master switch of every /api route, Core and modules. A runtime setting (`expose_api`)
     * overrides this default; off, no API route answers.
     */
    'expose_api' => false,

    'api' => [
        /**
         * Requests a minute per token, or per client address when there is no token.
         */
        'rate_limit_per_minute' => 600,
    ],

    /**
     * Ceilings of the aggregate route and of the assistant tool built on it. A value below 1 or not numeric is
     * replaced by its default (see AggregateLimits).
     */
    'aggregate' => [
        /**
         * Measures one request may compute.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'max_measures' => env('CORE_AGGREGATE_MAX_MEASURES', 3),

        /**
         * Groups one request may return.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'max_groups' => env('CORE_AGGREGATE_MAX_GROUPS', 50),

        /**
         * Points one result may hold: a bucketed period gives one point per bucket.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'max_points' => env('CORE_AGGREGATE_MAX_POINTS', 400),

        /**
         * Longest period one request may span, in days.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'max_period_days' => env('CORE_AGGREGATE_MAX_PERIOD_DAYS', 1096),

        /**
         * Objects the assistant may put in one message; read by the AI module's `show_widget` tool, ignored by the
         * route.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'max_objects_per_message' => env('CORE_AGGREGATE_MAX_OBJECTS_PER_MESSAGE', 6),

        /**
         * Aggregate requests a minute per user.
         */
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        'rate_per_minute' => env('CORE_AGGREGATE_RATE_PER_MINUTE', 60),
    ],

    'search' => [
        /**
         * Request words, per language: what a reader types to ask ("find me", "articoli su"), not what the
         * documents contain. The keyword search drops them (the vector search keeps the whole question), and
         * keeps the query whole when nothing else is left. Matching is whole word or phrase, case and accent
         * insensitive. A language with no list drops nothing.
         *
         * @var array<string, list<string>>
         */
        'request_words' => [
            'en' => [
                'can you', 'could you', 'find me', 'show me', 'give me', 'tell me about', 'search for',
                'look for', 'looking for', 'i am looking for', "i'm looking for", 'i want', 'i need', 'are there',
                'is there', 'articles about', 'articles on', 'articles', 'documents about', 'documents on',
                'documents', 'news about', 'news on', 'news', 'information about', 'information on',
                'anything about', 'something about', 'please',
            ],
            'it' => [
                'puoi', 'potresti', 'trovami', 'cercami', 'mostrami', 'fammi vedere', 'dammi',
                'vorrei', 'voglio', 'cerco', 'ci sono', "c'è", 'esistono', 'articoli su', 'articoli sul',
                'articoli sulla', 'articoli relativi a', 'articoli riguardanti', 'articoli che parlano di',
                'articoli', 'documenti su', 'documenti relativi a', 'documenti', 'notizie su', 'notizie sul',
                'notizie sulla', 'notizie', 'informazioni su', 'qualcosa su', 'qualcosa sul', 'per favore',
            ],
        ],
    ],

    'api_tokens' => [
        /**
         * Longest life of a personal access token, in days.
         */
        'max_lifetime_days' => 365,
    ],

    /*
     * How near an expiry has to be for HasValidity's `expiring` scope to report a
     * record, when the caller names no window of its own. Hours, because the right
     * answer differs by model: a task expires in days, a licence in months, so a
     * model can override it with `protected static int $expiring_within_hours`.
     */
    'validity' => [
        'expiring_within_hours' => 48,
    ],

    'extended_class_suffix' => '_extended',

    'editor' => env('APP_EDITOR', 'VSCode'),

    'filament' => [
        'tabs_counts_ttl_seconds' => 60,
    ],

    'media' => [
        /**
         * Time-to-live, in hours, for pending media drafts (the token-keyed bucket
         * that backs CREATE forms). Drafts older than this are pruned, together with
         * their staged media, by the core:prune-media-drafts command.
         */
        'draft_ttl_hours' => 24,

        /**
         * Minutes a temporary URL of the API media projection stays valid, on a disk whose driver can sign URLs.
         */
        'signed_url_ttl_minutes' => 60,
    ],

    'acl' => [
        /**
         * Maximum number of users for targeted ACL cache invalidation.
         * When the number of users with a given permission exceeds this threshold,
         * the service falls back to flushing all ACL-prefixed cache keys instead
         * of deleting individual user-scoped entries.
         */
        'clear_threshold' => 500,
    ],

    /**
     * Ceilings of the CRUD read API. A value below 1 is replaced by 1.
     */
    'crud' => [
        /**
         * Rows one read may ask for: `pagination`, `limit` and the width of a `from`-`to` range (HTTP requests are
         * refused above it), and the roots a tree read without a key returns.
         */
        'max_page_size' => 500,

        /**
         * Versions a history read returns, by default and at most (an explicit `limit` above it is refused).
         */
        'max_history' => 200,

        /**
         * Rows a facet on a computed attribute (no column to group on) may hydrate; above it the request is refused.
         */
        'max_facet_rows' => 5000,

        /**
         * Records one write request may name (a JSON array of bodies, or one patch on a list of keys); above it the request is refused with 422.
         */
        'bulk_max_ids' => 200,
    ],

    'cache' => [
        /**
         * When true, the cache warming command (cache:warm) is executed automatically
         * during application boot via $app->booted(), after all service providers
         * have been registered. Useful for reducing cold-cache penalties after deployment.
         *
         * Defaults to false to avoid unexpected DB queries on every boot.
         */
        'warm_on_boot' => false,

        /**
         * Seconds a cached value may take to compute, from its lookup to its store, on the Redis label index. A store
         * that comes later is refused (the value is recomputed on the next read), and the flush records that refuse
         * stale write-backs expire after the largest window a host announced, so hosts may run with different
         * windows and the records cost memory only for the labels flushed in the last window.
         */
        'label_store_window' => 60,
    ],

    // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
    'deepl_api_key' => env('DEEPL_API_KEY'),

    /**
     * Notification settings for pending approvals.
     * Sends notifications to admins when records are waiting for moderation.
     */
    'notifications' => [
        /** Days a read database notification is kept before `notifications:prune` deletes it; `0` disables pruning. */
        'retention_days' => 90,
        'approvals' => [
            'recipients' => [
                'roles' => ['admin', 'superadmin'],
            ],
        ],
    ],
];
