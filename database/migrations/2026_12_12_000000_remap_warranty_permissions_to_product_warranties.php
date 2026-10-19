<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The warranty-policies feature seeded two permission namespaces:
 * warranty.* (what the API map enforced) and product_warranties.* (what
 * the UI and role screens check). The canonical namespace is
 * product_warranties.* — this migration moves every role grant from the
 * legacy codes to their product_warranties equivalent, then removes the
 * legacy permission rows so the two can never drift again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $legacy = DB::table('permissions')->where('code', 'like', 'warranty.%')->get(['id', 'code']);

        foreach ($legacy as $old) {
            $suffix = substr($old->code, strlen('warranty.'));
            $newId = DB::table('permissions')
                ->where('code', "product_warranties.{$suffix}")
                ->value('id');

            if (! $newId) {
                continue;
            }

            $roleIds = DB::table('permission_role')
                ->where('permission_id', $old->id)
                ->pluck('role_id');

            foreach ($roleIds as $roleId) {
                // A role holding both codes keeps exactly one grant.
                DB::table('permission_role')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $newId],
                    ['role_id' => $roleId, 'permission_id' => $newId]
                );
            }

            DB::table('permission_role')->where('permission_id', $old->id)->delete();
        }

        DB::table('permissions')->where('code', 'like', 'warranty.%')->delete();
    }

    public function down(): void
    {
        // Restoring the legacy rows is enough — grants cannot be
        // reconstructed once product_warranties holds them.
        DB::table('permissions')->insert([
            ['name' => 'View Warranty Policies', 'code' => 'warranty.view', 'description' => 'View warranty policies and policy details.', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Create Warranty Policies', 'code' => 'warranty.create', 'description' => 'Create new warranty policies.', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Edit Warranty Policies', 'code' => 'warranty.edit', 'description' => 'Edit existing warranty policies.', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Delete Warranty Policies', 'code' => 'warranty.delete', 'description' => 'Delete warranty policies.', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Manage Warranty Policies', 'code' => 'warranty.manage', 'description' => 'Full access to manage all warranty policy operations.', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }
};
