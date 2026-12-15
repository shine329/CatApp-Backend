<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\Workspace;

it('has the 51 permission keys from the console', function () {
    expect(Permissions::keys())->toHaveCount(51)
        ->and(Permissions::keys())->toContain('partner.portal', 'internal.finance.view', 'audit.view');
});

it('defines the six default roles with valid bundles', function () {
    $roles = collect(Permissions::defaultRoles())->keyBy('key');

    expect($roles->keys()->all())->toBe(['super_admin', 'operations_manager', 'customer_care', 'partner_relations', 'accounts', 'service_partner']);

    foreach ($roles as $role) {
        expect(Permissions::validateRoleBundle(Workspace::from($role['workspace']), $role['permissions']))->toBe([]);
    }

    expect($roles['super_admin']['permissions'])->toHaveCount(50)->not->toContain('partner.portal')
        ->and($roles['service_partner']['permissions'])->toBe(['partner.portal'])
        ->and($roles['accounts']['permissions'])->toContain('commissions.manage', 'events.view.all', 'internal.finance.view')
        ->and($roles['customer_care']['permissions'])->not->toContain('internal.finance.view');
});

it('refuses partner roles holding staff permissions and the reverse', function () {
    expect(Permissions::validateRoleBundle(Workspace::Partner, ['partner.portal', 'events.view.all']))->not->toBe([])
        ->and(Permissions::validateRoleBundle(Workspace::Internal, ['partner.portal']))->not->toBe([])
        ->and(Permissions::validateRoleBundle(Workspace::Internal, ['no.such.permission']))->not->toBe([]);
});
