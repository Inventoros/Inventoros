<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verify at the scan station added verify_without_serial: verify a unit of a
 * serial-tracked product whose serial cannot be read. RoleSeeder only reaches
 * fresh installs, so the existing built-in Administrator and Manager roles get
 * it here (administrators already hold every permission implicitly; this
 * keeps the stored list complete). Only the system roles are changed: an
 * organization's own role, even one holding a system slug, and other custom
 * roles are left for their owners.
 */
return new class extends Migration
{
    private const PERMISSION = 'verify_without_serial';

    private const ROLES = ['system-administrator', 'system-manager'];

    public function up(): void
    {
        $this->apply(grant: true);
    }

    public function down(): void
    {
        $this->apply(grant: false);
    }

    private function apply(bool $grant): void
    {
        $roles = DB::table('roles')
            ->whereIn('slug', self::ROLES)
            ->where('is_system', true)
            ->whereNull('organization_id')
            ->get(['id', 'permissions']);

        foreach ($roles as $role) {
            $permissions = json_decode((string) ($role->permissions ?? '[]'), true) ?: [];

            if (in_array(self::PERMISSION, $permissions, true) === $grant) {
                continue;
            }

            $updated = $grant
                ? [...$permissions, self::PERMISSION]
                : array_values(array_diff($permissions, [self::PERMISSION]));

            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($updated)]);
        }
    }
};
