<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $pageId = DB::table('pages')->where('key', 'lugares')->value('id');
        $name = 'terrenos.self_assign';

        $permissionId = DB::table('permissions')->where('name', $name)->value('id');
        $payload = [
            'display_name' => 'Elegir lote',
            'module' => 'lugares',
            'page_id' => $pageId,
            'action' => 'self_assign',
            'sort_order' => 16,
            'updated_at' => $now,
        ];

        if ($permissionId) {
            DB::table('permissions')->where('id', $permissionId)->update($payload);
            $permissionId = (int) $permissionId;
        } else {
            $permissionId = (int) DB::table('permissions')->insertGetId([
                'name' => $name,
                ...$payload,
                'created_at' => $now,
            ]);
        }

        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);

        if ($pivot) {
            $roleIds = DB::table('roles')
                ->whereIn('name', ['director', 'subdirector'])
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                $exists = DB::table($pivot)
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();
                if (! $exists) {
                    DB::table($pivot)->insert([
                        'role_id' => (int) $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
                $this->forgetRolePermissionCache((int) $roleId);
            }
        }

        Cache::forget('permissions:all:names');
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', 'terrenos.self_assign')->value('id');
        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);

        if ($permissionId && $pivot) {
            DB::table($pivot)->where('permission_id', $permissionId)->delete();
        }

        if ($permissionId) {
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        Cache::forget('permissions:all:names');
    }

    private function forgetRolePermissionCache(int $roleId): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'active_rol_id')) {
            return;
        }

        $userIds = DB::table('users')->where('active_rol_id', $roleId)->pluck('id');
        foreach ($userIds as $userId) {
            Cache::forget("user:{$userId}:permissions");
            Cache::forget("user:{$userId}:permissions:all");
            Cache::forget("user:{$userId}:permissions:{$roleId}");
        }
    }
};
