<?php

namespace App\Modules\Suite\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The line between the platform schema and the Business Suite schema.
 *
 * The default connection holds `atutu`: accounts and sign-in, the public
 * directory, the app and plan catalogues, and the tenant registry
 * (`suite_workspaces`, `suite_members`, `suite_settings`) — the rows that turn
 * an Atutu business account into a workspace it is allowed to open. This
 * connection holds `atutu_business`: what a workspace does once it is inside,
 * isolated per tenant by `workspace_id`.
 *
 * Two rules follow from that split, and `tests/Feature/BusinessSchemaBoundaryTest`
 * keeps them true:
 *
 * 1. A table in the inventory below is only ever created and queried on the
 *    business connection. A table outside it stays on the default connection.
 *    Tenant-owned models get here through `BelongsToWorkspace`, so a model never
 *    has to remember which side of the line its table is on.
 * 2. Nothing joins or subqueries across the line. MySQL resolves an unqualified
 *    table name in whichever schema the connection chose, so `whereHas` across
 *    the boundary silently becomes "table not found". A read that needs both
 *    halves resolves the ids on one side first, then queries the other.
 *
 * Foreign keys therefore stop at the boundary: `workspace_id`, `user_id` and the
 * rest are plain indexed columns, and integrity is the application's job — the
 * tenant always comes from the resolved seat (`SuiteContext`), never from a
 * payload, which is the guarantee the suite already relied on while everything
 * shared one schema.
 */
final class BusinessSchema
{
    /**
     * The connection name the suite's data lives on.
     */
    public const CONNECTION = 'business';

    /**
     * Tables that name the tenant and the seat, and stay with the accounts.
     *
     * They are the link between an Atutu login and `atutu_business`, so the
     * platform must be able to answer "may this account open workspace 7" before
     * the business schema is touched at all.
     */
    public const TENANT_REGISTRY_TABLES = [
        'suite_settings',
        'suite_members',
        'suite_workspaces',
    ];

    /**
     * Every table owned by a workspace: tenant rows, and the detail rows whose
     * only parent is a tenant table.
     */
    public const TABLES = [
        // Books.
        'accounting_accounts',
        'accounting_bank_accounts',
        'accounting_bank_rules',
        'accounting_bank_transactions',
        'accounting_budget_lines',
        'accounting_budgets',
        'accounting_document_events',
        'accounting_document_items',
        'accounting_document_templates',
        'accounting_documents',
        'accounting_items',
        'accounting_journal_lines',
        'accounting_journals',
        'accounting_parties',
        'accounting_payment_allocations',
        'accounting_payments',
        'accounting_portal_links',
        'accounting_recurring_rules',
        'accounting_stock_moves',
        'accounting_tax_periods',
        'accounting_tax_rates',

        // CRM.
        'crm_activities',
        'crm_assignment_rules',
        'crm_deals',
        'crm_forecast_targets',
        'crm_lead_conversions',
        'crm_lead_history',
        'crm_lead_sources',
        'crm_lead_statuses',
        'crm_leads',
        'crm_pipelines',
        'crm_stage_gates',
        'crm_stages',

        // Desk and Help Center.
        'desk_canned_responses',
        'desk_sla_policies',
        'desk_threads',
        'desk_tickets',
        'help_articles',
        'help_categories',

        // Organization, people and HR.
        'employee_profiles',
        'hr_attendance_records',
        'hr_leave_requests',
        'hr_leave_types',
        'organization_applications',
        'organization_branches',
        'organization_departments',
        'organization_invitations',
        'organization_team_members',
        'organization_teams',

        // Shared business masters.
        'announcements',
        'api_logs',
        'application_favorites',
        'data_retention_policies',
        'export_jobs',
        'import_jobs',
        'message_templates',
        'party_addresses',
        'party_contact_channels',
        'price_list_items',
        'price_lists',
        'scheduled_tasks',
        'usage_records',

        // Workflow, automation and delivery.
        'approval_actions',
        'approval_steps',
        'approvals',
        'webhook_deliveries',
        'webhook_endpoints',
        'workflow_run_logs',
        'workflow_runs',
        'workflow_steps',
        'workflows',

        // Integrations and licensing held per workspace.
        'integration_credentials',
        'integrations',
        'suite_billing_invoice_items',
        'suite_billing_invoices',
        'suite_subscription_items',
        'suite_subscriptions',

        // Suite platform rows that carry a tenant: grants, customisation, ops.
        'assistant_threads',
        'assistant_turns',
        'suite_access_policies',
        'suite_attachments',
        'suite_automation_runs',
        'suite_automations',
        'suite_custom_fields',
        'suite_custom_values',
        'suite_field_permissions',
        'suite_module_permissions',
        'suite_role_permissions',
        'suite_sequences',
        'suite_taggings',
        'suite_tags',
        'suite_user_permissions',
        'suite_views',

        // Gold POS.
        'gold_pos_branches',
        'gold_pos_lots',
        'gold_pos_movements',
        'gold_pos_pawn_payments',
        'gold_pos_pawns',
        'gold_pos_rates',
        'gold_pos_ticket_lines',
        'gold_pos_tickets',
    ];

    /**
     * Tables the suite may only reach as separate queries, because they stay
     * with the accounts. Named here so a cross-boundary read is a decision, not
     * an accident a query builder can make on someone's behalf.
     */
    public const PLATFORM_COUNTERPARTS = [
        'application_categories',
        'application_modules',
        'businesses',
        'market_price_items',
        'mini_apps',
        'payments',
        'suite_permissions',
        'suite_plan_features',
        'suite_plans',
        'suite_settings',
        'users',
        'vendors',
    ];

    public static function owns(string $table): bool
    {
        return in_array($table, self::TABLES, true);
    }

    /**
     * The connection a table belongs on. Platform tables answer with the
     * configured default so callers never hard-code `mysql`.
     */
    public static function connectionFor(string $table): string
    {
        return self::owns($table) ? self::CONNECTION : (string) config('database.default');
    }

    /**
     * Run one unit of work over both halves of the split.
     *
     * `DB::transaction` only wraps the default connection, so a purchase that
     * writes the wallet movement on the platform and the subscription on the
     * business schema committed one side while rolling back the other — a
     * refused payment left a licensed subscription behind. The business
     * transaction opens first and the platform transaction nests inside it, so
     * a throw on either side undoes both. The two connections still commit one
     * after the other: no driver here offers a cross-database transaction, and
     * callers that only touch one side stay free to transact on that side alone.
     */
    public static function transaction(Closure $callback): mixed
    {
        return DB::connection(self::CONNECTION)->transaction(
            static fn () => DB::connection((string) config('database.default'))->transaction($callback),
        );
    }

    /**
     * Whether the suite is running on its own schema.
     *
     * Both halves may share one database — the state a checkout is in before
     * `business:split` has run, and the state the SQLite test database runs in.
     * Code that must not assume either shape asks this instead of comparing
     * connection names.
     */
    public static function isSplit(): bool
    {
        $business = self::databaseName(self::CONNECTION);

        return $business !== null
            && $business !== self::databaseName((string) config('database.default'));
    }

    public static function databaseName(?string $connection = null): ?string
    {
        $name = config('database.connections.'.($connection ?? self::CONNECTION).'.database');

        return is_string($name) && $name !== '' ? $name : null;
    }
}
