<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Roles and the permissions each one grants.
     *
     * @var array<string, list<string>>
     */
    private const ROLES = [
        'admin' => [
            'crane.view', 'crane.manage', 'km.record', 'maintenance.create',
            'fault.create', 'fault.resolve', 'report.export',
            'sites.view_all', 'sites.manage', 'users.manage',
            'tires.intake', 'tires.transfer', 'tires.damage', 'tires.owner_return', 'tires.return', 'tires.report', 'tires.logs',
            'employees.view', 'employees.manage', 'groups.manage', 'patterns.manage',
            'rosters.manage', 'rosters.approve', 'transfers.approve', 'callsigns.manage',
            'leave.request', 'leave.approve', 'cover.manage',
            'points.manage', 'points.approve', 'rewards.approve',
            'reports.view', 'reports.hr', 'audit.view', 'settings.manage',
        ],
        'supervisor' => [
            'crane.view', 'crane.manage', 'km.record', 'maintenance.create',
            'fault.create', 'fault.resolve', 'report.export', 'sites.view_all',
            'tires.intake', 'tires.transfer', 'tires.damage', 'tires.owner_return', 'tires.return', 'tires.report', 'tires.logs',
            'employees.view', 'employees.manage', 'groups.manage', 'patterns.manage',
            'rosters.manage', 'rosters.approve', 'transfers.approve', 'callsigns.manage',
            'leave.approve', 'cover.manage', 'reports.view',
        ],
        'technician' => [
            'crane.view', 'km.record', 'maintenance.create', 'fault.create', 'fault.resolve',
            'tires.intake', 'tires.transfer', 'tires.damage', 'tires.owner_return', 'tires.return', 'tires.report', 'tires.logs',
            'leave.request',
        ],
        'employee' => [
            'leave.request',
        ],
        'viewer' => [
            'crane.view', 'report.export',
        ],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $allPermissions = collect(self::ROLES)->flatten()->unique();

        foreach ($allPermissions as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        foreach (self::ROLES as $roleName => $permissionNames) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($permissionNames);
        }
    }
}
