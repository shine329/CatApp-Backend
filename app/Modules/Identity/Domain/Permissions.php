<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Permission keys and default roles, ported one-to-one from the console's
 * `src/app/core/models/permissions.ts` (PERMISSIONS, DEFAULT_ROLES) and
 * `docs/ROLE_PERMISSION_MATRIX.md`. Code checks permissions, never role names.
 *
 * Keep this file in step with permissions.ts; `PermissionsCatalogTest` pins the
 * keys and the default role bundles.
 */
final class Permissions
{
    public const PARTNER_PORTAL = 'partner.portal';

    /** @var array<string, string> key => label */
    public const ALL = [
        // Dashboard and work
        'dashboard.view' => 'View internal dashboard',
        'dashboard.finance' => 'See financial figures on dashboards',
        'tasks.view.team' => 'View team tasks and workloads',
        'tasks.assign' => 'Assign and reassign tasks',
        // Events
        'events.view.all' => 'View all events',
        'events.view.assigned' => 'View assigned events',
        'events.create' => 'Create events on behalf of customers',
        'events.edit' => 'Edit event requirements',
        'events.assign' => 'Assign customer care executives',
        'events.cancel' => 'Cancel events and service requests',
        'events.export' => 'Export event lists',
        // Quotations and proposals
        'quotations.request' => 'Send quotation requests to partners',
        'quotations.review' => 'Review quotations and request revisions',
        'quotations.approve' => 'Approve quotations for publication',
        'pricing.override' => 'Approve customer-facing pricing overrides',
        'proposals.create' => 'Create proposals',
        'proposals.approve' => 'Approve proposals',
        'proposals.publish' => 'Publish proposals to customers',
        'internal.finance.view' => 'See partner payable amounts, commission and margins',
        // Bookings
        'bookings.view' => 'View bookings',
        'bookings.confirm' => 'Confirm bookings',
        'bookings.manage' => 'Reschedule, replace partner, cancel bookings',
        // Customers
        'customers.view' => 'View customers',
        'customers.manage' => 'Create and edit customers',
        'customers.merge' => 'Merge duplicate customers',
        'customers.contact.view' => 'See customer phone and email',
        // Partners
        'partners.view' => 'View service partners',
        'partners.manage' => 'Create and edit partners',
        'partners.verify' => 'Approve, reject and suspend partners',
        // Communication and support
        'comms.view' => 'Use the communication centre',
        'support.view' => 'View support tickets',
        'support.manage' => 'Assign and escalate support tickets',
        // Finance
        'payments.view' => 'View customer payments',
        'payments.verify' => 'Verify payments and record manual payments',
        'invoices.view' => 'View invoices',
        'settlements.view' => 'View partner settlements',
        'settlements.prepare' => 'Prepare partner settlements',
        'settlements.approve' => 'Approve partner settlements',
        'commissions.manage' => 'Manage commission rules',
        'refunds.view' => 'View refunds and cancellations',
        'refunds.approve' => 'Approve refunds',
        'refunds.complete' => 'Record refund completion',
        // Management
        'reports.view' => 'View reports',
        'reports.finance' => 'View financial reports',
        'reports.export' => 'Export reports',
        'content.manage' => 'Manage app content',
        'catalog.manage' => 'Manage event and service categories and forms',
        'users.manage' => 'Manage users, roles and permissions',
        'settings.manage' => 'Manage system settings',
        'audit.view' => 'View audit logs',
        // Service partner workspace
        'partner.portal' => 'Use the service partner workspace',
    ];

    private const FINANCE = [
        'payments.view', 'payments.verify', 'invoices.view', 'settlements.view', 'settlements.prepare',
        'refunds.view', 'refunds.complete', 'reports.view', 'reports.finance', 'reports.export',
        'internal.finance.view', 'dashboard.finance', 'bookings.view', 'customers.view', 'partners.view',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::ALL);
    }

    /**
     * Default role definitions (seed). Editable at runtime by users with users.manage.
     *
     * @return list<array{key: string, name: string, description: string, permissions: list<string>, system: bool, workspace: string}>
     */
    public static function defaultRoles(): array
    {
        return [
            [
                'key' => 'super_admin',
                'name' => 'Super Admin',
                'description' => 'Complete platform access.',
                'permissions' => array_values(array_filter(self::keys(), fn (string $p): bool => $p !== self::PARTNER_PORTAL)),
                'system' => true,
                'workspace' => Workspace::Internal->value,
            ],
            [
                'key' => 'operations_manager',
                'name' => 'Operations Manager',
                'description' => 'Oversees events, assignments, proposals, bookings and escalations.',
                'permissions' => [
                    'dashboard.view', 'dashboard.finance', 'tasks.view.team', 'tasks.assign',
                    'events.view.all', 'events.view.assigned', 'events.create', 'events.edit', 'events.assign', 'events.cancel', 'events.export',
                    'quotations.request', 'quotations.review', 'quotations.approve', 'pricing.override',
                    'proposals.create', 'proposals.approve', 'proposals.publish', 'internal.finance.view',
                    'bookings.view', 'bookings.confirm', 'bookings.manage',
                    'customers.view', 'customers.manage', 'customers.merge', 'customers.contact.view',
                    'partners.view', 'comms.view', 'support.view', 'support.manage',
                    'payments.view', 'refunds.view', 'refunds.approve', 'reports.view', 'reports.export', 'audit.view',
                ],
                'system' => true,
                'workspace' => Workspace::Internal->value,
            ],
            [
                'key' => 'customer_care',
                'name' => 'Customer Care Executive',
                'description' => 'Manages assigned events, customers, quotations and proposals.',
                'permissions' => [
                    'dashboard.view', 'events.view.assigned', 'events.create', 'events.edit',
                    'quotations.request', 'quotations.review', 'proposals.create', 'proposals.publish',
                    'bookings.view', 'customers.view', 'customers.manage', 'customers.contact.view',
                    'partners.view', 'comms.view', 'support.view', 'payments.view',
                ],
                'system' => true,
                'workspace' => Workspace::Internal->value,
            ],
            [
                'key' => 'partner_relations',
                'name' => 'Partner Relationship Manager',
                'description' => 'Onboards, verifies and supports service partners.',
                'permissions' => [
                    'dashboard.view', 'partners.view', 'partners.manage', 'partners.verify',
                    'comms.view', 'support.view', 'reports.view', 'bookings.view', 'events.view.all',
                ],
                'system' => true,
                'workspace' => Workspace::Internal->value,
            ],
            [
                'key' => 'accounts',
                'name' => 'Accounts Executive',
                'description' => 'Payments, invoices, settlements, refunds and commission.',
                'permissions' => ['dashboard.view', ...self::FINANCE, 'commissions.manage', 'events.view.all'],
                'system' => true,
                'workspace' => Workspace::Internal->value,
            ],
            [
                'key' => 'service_partner',
                'name' => 'Service Partner',
                'description' => 'External partner workspace: requests, quotations, bookings and settlements.',
                'permissions' => [self::PARTNER_PORTAL],
                'system' => true,
                'workspace' => Workspace::Partner->value,
            ],
        ];
    }

    /**
     * Design § 6.1: partner roles may hold only `partner.portal`; internal roles
     * may not hold it.
     *
     * @param  list<string>  $permissions
     * @return list<string> problems, empty when valid
     */
    public static function validateRoleBundle(Workspace $workspace, array $permissions): array
    {
        $problems = [];
        foreach ($permissions as $p) {
            if (! self::exists($p)) {
                $problems[] = "Unknown permission: {$p}";
            } elseif ($workspace === Workspace::Partner && $p !== self::PARTNER_PORTAL) {
                $problems[] = "Partner roles may hold only partner.portal, not {$p}";
            } elseif ($workspace === Workspace::Internal && $p === self::PARTNER_PORTAL) {
                $problems[] = 'Internal roles may not hold partner.portal';
            }
        }

        return $problems;
    }
}
