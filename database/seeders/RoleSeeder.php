<?php

namespace Database\Seeders;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create 3 base system roles matching the base user roles
        // These are system-wide and cannot be deleted

        // Administrator Role - Full system access
        $this->systemRole('system-administrator', [
                'name' => 'Administrator',
                'description' => 'Full system access with all permissions.',
                'organization_id' => null,
                'is_system' => true,
                'permissions' => collect(Permission::cases())->map(fn($p) => $p->value)->toArray(),
            ]
        );

        // Manager Role - Can manage inventory, orders, and view reports
        $this->systemRole('system-manager', [
                'name' => 'Manager',
                'description' => 'Can manage inventory, orders, categories, and view reports.',
                'organization_id' => null,
                'is_system' => true,
                'permissions' => [
                    Permission::VIEW_PRODUCTS->value,
                    Permission::CREATE_PRODUCTS->value,
                    Permission::EDIT_PRODUCTS->value,
                    Permission::DELETE_PRODUCTS->value,
                    Permission::MANAGE_CATEGORIES->value,
                    Permission::MANAGE_LOCATIONS->value,

                    // Managers oversee the whole organization's stock, so a
                    // warehouse assignment never narrows what they see.
                    Permission::ACCESS_ALL_WAREHOUSES->value,

                    Permission::VIEW_ORDERS->value,
                    Permission::CREATE_ORDERS->value,
                    Permission::EDIT_ORDERS->value,
                    Permission::DELETE_ORDERS->value,
                    Permission::APPROVE_ORDERS->value,

                    // Managers sign off on the approval workflows an
                    // organization turns on (all off by default).
                    Permission::APPROVE_PURCHASE_ORDERS->value,
                    Permission::APPROVE_STOCK_ADJUSTMENTS->value,
                    Permission::APPROVE_STOCK_TRANSFERS->value,

                    // Managers may verify a unit at the scan station when
                    // its serial label cannot be read.
                    Permission::VERIFY_WITHOUT_SERIAL->value,

                    Permission::VIEW_PAYMENTS->value,
                    Permission::RECORD_PAYMENTS->value,

                    Permission::VIEW_SHIPMENTS->value,
                    Permission::CREATE_SHIPMENTS->value,

                    Permission::VIEW_STOCK_AUDITS->value,
                    Permission::CREATE_STOCK_AUDITS->value,

                    Permission::VIEW_REPORTS->value,
                    Permission::EXPORT_DATA->value,
                    Permission::IMPORT_DATA->value,

                    Permission::VIEW_SETTINGS->value,
                ],
            ]
        );

        // Member Role - Basic access
        $this->systemRole('system-member', [
                'name' => 'Member',
                'description' => 'Basic access to view and manage assigned tasks.',
                'organization_id' => null,
                'is_system' => true,
                'permissions' => [
                    Permission::VIEW_PRODUCTS->value,
                    Permission::VIEW_ORDERS->value,
                ],
            ]
        );

        $this->command->info('3 base system roles created successfully.');
    }

    /**
     * Create or update a built-in role. Only a role that already is a system
     * role (flagged, no organization) is updated: roles.slug is unique across
     * all roles, and an organization's own role can hold the slug when it was
     * created before the system role existed. Adopting that role would hand
     * its organization's role to every organization, and leaving it would let
     * its slug stand in for the system role, so it gets a new slug instead and
     * keeps its name, organization, permissions and holders.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function systemRole(string $slug, array $attributes): void
    {
        $role = Role::systemBySlug($slug);

        if ($role === null) {
            $holder = Role::where('slug', $slug)->first();

            if ($holder !== null) {
                $holder->slug = $holder->generateUniqueSlug($slug);
                $holder->save();

                $this->command?->warn("Role #{$holder->id} (organization {$holder->organization_id}) used the system slug '{$slug}'; its slug is now '{$holder->slug}'.");
            }

            $role = new Role(['slug' => $slug]);
        }

        $role->fill(array_merge($attributes, ['organization_id' => null, 'is_system' => true]))->save();
    }
}
