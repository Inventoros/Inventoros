<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'manage_members';

    public function up(): void
    {
        $this->updatePermission(grant: true);
    }

    public function down(): void
    {
        $this->updatePermission(grant: false);
    }

    private function updatePermission(bool $grant): void
    {
        $role = DB::table('roles')
            ->where('slug', 'system-administrator')
            ->where('is_system', true)
            ->whereNull('organization_id')
            ->first(['id', 'permissions']);

        if ($role === null) {
            return;
        }

        $permissions = json_decode($role->permissions ?? '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];
        if (in_array(self::PERMISSION, $permissions, true) === $grant) {
            return;
        }

        $updated = $grant
            ? [...$permissions, self::PERMISSION]
            : array_values(array_diff($permissions, [self::PERMISSION]));

        DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($updated, JSON_THROW_ON_ERROR)]);
    }
};
