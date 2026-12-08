<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** @var list<string> */
    private const WORKFORCE_PERMISSIONS = [
        'employees.view',
        'employees.manage',
        'groups.manage',
        'patterns.manage',
        'rosters.manage',
        'rosters.approve',
        'transfers.approve',
        'callsigns.manage',
        'leave.request',
        'leave.approve',
        'cover.manage',
        'points.manage',
        'points.approve',
        'rewards.approve',
        'reports.view',
        'reports.hr',
        'audit.view',
        'settings.manage',
    ];

    /** @var list<string> */
    private const SUPERVISOR_PERMISSIONS = [
        'employees.view',
        'employees.manage',
        'groups.manage',
        'patterns.manage',
        'rosters.manage',
        'rosters.approve',
        'transfers.approve',
        'callsigns.manage',
        'leave.approve',
        'cover.manage',
        'reports.view',
    ];

    /**
     * Adds the workforce permissions and the employee role. Admins get everything; supervisors get
     * the operational permissions; the employee role gets only the leave request.
     */
    public function up(): void
    {
        foreach (self::WORKFORCE_PERMISSIONS as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'web'])
            ->givePermissionTo(['leave.request']);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'])
            ->givePermissionTo(self::WORKFORCE_PERMISSIONS);

        Role::firstOrCreate(['name' => 'supervisor', 'guard_name' => 'web'])
            ->givePermissionTo(self::SUPERVISOR_PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::WORKFORCE_PERMISSIONS)->where('guard_name', 'web')->delete();
        Role::where('name', 'employee')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
