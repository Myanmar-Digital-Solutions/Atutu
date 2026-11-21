<?php

namespace App\Modules\Authorization\Support;

/**
 * The permission catalogue lives in code, not in the database: a permission only
 * exists when some code checks for it, so seeding from code keeps the table honest
 * and makes removal of a permission a code review, not a data edit.
 *
 * The seeder syncs these rows into `suite_permissions`; grants and overrides then
 * reference them per workspace.
 */
final class PermissionCatalog
{
    /**
     * @return array<string, array<string, string>> app => key => label
     */
    public static function all(): array
    {
        return [
            'accounting' => [
                'documents.create' => 'Create invoices, quotes and bills',
                'documents.approve' => 'Approve and post accounting documents',
                'documents.void' => 'Void posted documents',
                'ledger.post' => 'Post and reverse journal entries',
                'bank.reconcile' => 'Reconcile bank transactions',
            ],
            'crm' => [
                'leads.view' => 'Read the lead list',
                'leads.create' => 'Capture leads',
                'leads.edit' => 'Edit a lead',
                'leads.assign' => 'Hand leads to another seat',
                'leads.convert' => 'Convert leads to deals',
                'leads.delete' => 'Delete leads',
                'leads.duplicates' => 'Mark a lead a duplicate of another',
                'leads.import' => 'Import leads from a spreadsheet',
                'leads.export' => 'Export leads to a spreadsheet',
                'leads.scoring' => 'Re-score the lead list',
                'leads.settings.manage' => 'Change the lead statuses and sources',
                'deals.discount' => 'Approve deal discounts',
                'deals.gates.manage' => 'Set what a stage demands before a deal enters',
                'deals.forecast' => 'Set the sales targets a forecast is read against',
                'parties.export' => 'Export party master data',
            ],
            'people' => [
                'employees.view' => 'View employee profiles',
                'employees.manage' => 'Manage employee profiles',
                'attendance.view' => 'View team attendance',
                'attendance.manage' => 'Mark attendance and change attendance settings',
                'leave.review' => 'Review team leave requests',
                'leave.types.manage' => 'Manage leave types',
            ],
            'desk' => [
                'tickets.assign' => 'Reassign tickets to other agents',
                'tickets.escalate' => 'Escalate tickets beyond priority rules',
                'tickets.close' => 'Close tickets without a thread reply',
            ],
            'help-center' => [
                'articles.publish' => 'Publish help articles',
                'articles.delete' => 'Delete published articles',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keysFor(string $app): array
    {
        return array_keys(self::all()[$app] ?? []);
    }

    /**
     * What a permission is called in the words the settings screen shows. A key
     * nobody labelled is reported by its key, so a denial never says nothing.
     */
    public static function label(string $app, string $key): string
    {
        return self::all()[$app][$key] ?? $key;
    }
}
