<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** @var list<string> */
    private const TIRE_PERMISSIONS = [
        'tires.intake',
        'tires.transfer',
        'tires.damage',
        'tires.owner_return',
        'tires.return',
        'tires.report',
        'tires.logs',
    ];

    /**
     * Replaces the single "tires.manage" permission with one permission per tire action.
     * Roles that had "tires.manage" receive every new permission, so nobody loses access.
     */
    public function up(): void
    {
        foreach (self::TIRE_PERMISSIONS as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $oldPermission = Permission::where(['name' => 'tires.manage', 'guard_name' => 'web'])->first();

        if ($oldPermission !== null) {
            $oldPermission->roles->each(fn (Role $role) => $role->givePermissionTo(self::TIRE_PERMISSIONS));
            $oldPermission->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $oldPermission = Permission::firstOrCreate(['name' => 'tires.manage', 'guard_name' => 'web']);

        Role::all()
            ->filter(fn (Role $role): bool => $role->hasAnyPermission(self::TIRE_PERMISSIONS))
            ->each(fn (Role $role) => $role->givePermissionTo($oldPermission));

        Permission::whereIn('name', self::TIRE_PERMISSIONS)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
