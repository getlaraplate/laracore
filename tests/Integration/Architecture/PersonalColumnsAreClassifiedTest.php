<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Privacy\PersonalDataRegistry;
use Laraplate\Core\Privacy\PersonalDataStrategy;

uses(RefreshDatabase::class);

/**
 * A column that can hold data about a person must be classified: in the {@see Laraplate\Core\Privacy\PersonalDataMap} of
 * its model, which the export and the erasure read, or on the list below with the reason it is not personal data or not
 * covered yet. A new column that looks personal (a name, an email, a phone, an address, a birth date, a tax code, an IP
 * address) fails this test until somebody decides which. It reads the schema the migrations build, so a column added by a
 * later migration is seen too.
 */

/**
 * Whether a column name is one that can hold data about a person: a name, an email, a phone, an address, a birth date, a
 * tax code or an IP address. A timestamp about one of them (`email_verified_at`) is not.
 */
function personal_data_candidate(string $column): bool
{
    if (str_ends_with($column, '_at')) {
        return false;
    }

    return preg_match('/^(name|first_name|last_name|full_name|display_name|username|tax_code|fiscal_code|ip)$|email|phone|mobile|address|birth|^ip_|_ip$/', $column) === 1;
}

/**
 * Every column of the schema, as `table.column`, and with $candidates_only only the ones that can hold personal data.
 *
 * @return list<string>
 */
function personal_data_schema_columns(bool $candidates_only): array
{
    $found = [];

    foreach (Schema::getTables() as $table) {
        foreach (Schema::getColumns($table['name']) as $column) {
            if (! $candidates_only || personal_data_candidate($column['name'])) {
                $found[] = $table['name'] . '.' . $column['name'];
            }
        }
    }

    sort($found);

    return $found;
}

/**
 * The columns the registered maps classify, as `table.column`.
 *
 * @return list<string>
 */
function personal_data_classified_columns(): array
{
    $classified = [];

    foreach (resolve(PersonalDataRegistry::class)->maps() as $model => $map) {
        foreach ($map->columnNames() as $column) {
            $classified[] = (new $model())->getTable() . '.' . $column;
        }
    }

    sort($classified);

    return $classified;
}

/**
 * The candidate columns that are not personal data, or that nothing reads yet, as `table.column` under the reason. A new
 * entry needs its reason; "it is only a name" is not one for a column that names a person.
 *
 * @return array<string, list<string>>
 */
function personal_data_not_classified(): array
{
    $configuration = 'The name of a configuration or catalogue record the installation defines, not of a person.';
    $line = 'The description of a document line or a catalogue entry: the name of a thing sold or bought.';

    return [
        $configuration => [
            'core_cron_jobs.name', 'core_entities.name', 'core_fields.name', 'core_hierarchy_locks.name', 'core_modules.name',
            'core_presets.name', 'core_settings.name', 'core_templates.name', 'core_taxonomies_translations.name', 'core_tags_translations.name',
            'cms_locations.name', 'crm_opportunities.name', 'job_batches.name', 'vend_media.name', 'vend_permissions.name', 'vend_roles.name',
            'erp_accounts.name', 'erp_analytic_dimension_values.name', 'erp_analytic_dimensions.name', 'erp_bank_accounts.name', 'erp_items.name',
            'erp_partner_pools.name', 'erp_payment_terms.name', 'erp_price_lists.name', 'erp_projects.name', 'erp_sites.name', 'erp_warehouses.name',
            'mes_machine_sources.name', 'mes_quality_checks.name', 'mes_quality_plans.name', 'mes_shifts.name', 'mes_sparkplug_aliases.name',
            'mes_work_centers.name', 'sao_closure_policies.name', 'sao_connections.name', 'sao_environments.name', 'sao_labels.name',
            'sao_projects.name', 'sao_saved_filters.name', 'sao_source_profiles.name', 'sao_ticket_statuses.name', 'sao_ticket_types.name',
            'sao_workflow_schemes.name',
        ],
        $line => [
            'erp_price_list_items.name', 'erp_purchase_order_lines.name', 'erp_quotation_items.name', 'erp_sales_order_lines.name',
        ],
        'The legal entity the installation keeps its books for: the operator\'s own record, not a data subject.' => [
            'erp_companies.name', 'erp_companies.legal_address_line',
        ],
        'A VAT code (the rate and the treatment of a line), not the tax code of a person.' => [
            'erp_invoice_lines.tax_code', 'erp_journal_entry_lines.tax_code',
        ],
        'A label of a credential the user created, such as a device name. Credentials are not exported and go with the user.' => [
            'core_passkeys.name', 'personal_access_tokens.name',
        ],
        'Not covered in v1: no model reads it, so the export cannot reach it. The erasure of the user deletes it in the participants task.' => [
            'password_reset_tokens.email', 'sessions.ip_address',
        ],
    ];
}

/**
 * @return list<string>
 */
function personal_data_not_classified_columns(): array
{
    return array_merge(...array_values(personal_data_not_classified()));
}

it('recognises the columns that can hold data about a person', function (string $column, bool $expected): void {
    expect(personal_data_candidate($column))->toBe($expected);
})->with([
    ['name', true], ['first_name', true], ['username', true], ['email', true], ['billing_email', true], ['phone', true],
    ['address', true], ['address_line', true], ['legal_address_line', true], ['birth_date', true], ['ip', true], ['ip_address', true],
    ['file_name', false], ['class_name', false], ['description', false], ['tax_id', false], ['timezone', false], ['email_verified_at', false],
]);

it('classifies every column of the schema that can hold data about a person', function (): void {
    $unclassified = array_diff(personal_data_schema_columns(true), personal_data_classified_columns(), personal_data_not_classified_columns());

    expect(array_values($unclassified))->toBe([]);
});

it('fails for a new table with an unclassified email', function (): void {
    Schema::create('privacy_probe', function ($table): void {
        $table->id();
        $table->string('email');
    });

    $unclassified = array_diff(personal_data_schema_columns(true), personal_data_classified_columns(), personal_data_not_classified_columns());

    expect(array_values($unclassified))->toBe(['privacy_probe.email']);
});

it('lists no column the schema no longer has', function (): void {
    $schema = personal_data_schema_columns(false);

    expect(array_values(array_diff([...personal_data_classified_columns(), ...personal_data_not_classified_columns()], $schema)))->toBe([]);
});

it('does not list a classified column as not personal', function (): void {
    expect(array_values(array_intersect(personal_data_classified_columns(), personal_data_not_classified_columns())))->toBe([]);
});

it('gives every kept column the legal duty that keeps it', function (): void {
    foreach (resolve(PersonalDataRegistry::class)->maps() as $model => $map) {
        foreach ($map->columns as $column => $classification) {
            if ($classification['strategy'] === PersonalDataStrategy::Keep) {
                expect($classification['reason'] ?? '')->not->toBe('', "{$model}::{$column} is kept without a reason");
            }
        }
    }
});
