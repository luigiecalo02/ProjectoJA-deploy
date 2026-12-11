<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pages') || ! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $pageId = DB::table('pages')->where('key', 'campamentos')->value('id');
        $payload = [
            'name' => 'Campamentos',
            'route_name' => 'campamentos',
            'icon' => 'pi pi-compass',
            'sort_order' => 41,
            'is_active' => true,
            'description' => 'Campamentos y camporees activos',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('pages', 'front')) {
            $payload['front'] = 'project';
        }

        if (! $pageId) {
            $pageId = DB::table('pages')->insertGetId([
                'key' => 'campamentos',
                ...$payload,
                'created_at' => $now,
            ]);
        } else {
            DB::table('pages')->where('id', $pageId)->update($payload);
        }

        $name = 'campamentos.view';
        $existingId = DB::table('permissions')->where('name', $name)->value('id');
        $permPayload = [
            'display_name' => 'Ver campamentos',
            'module' => 'campamentos',
            'page_id' => $pageId,
            'action' => 'view',
            'sort_order' => 1,
            'updated_at' => $now,
        ];
        if ($existingId) {
            DB::table('permissions')->where('id', $existingId)->update($permPayload);
            $permissionId = (int) $existingId;
        } else {
            $permissionId = (int) DB::table('permissions')->insertGetId([
                'name' => $name,
                ...$permPayload,
                'created_at' => $now,
            ]);
        }

        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);
        if ($pivot) {
            $eventsViewId = DB::table('permissions')->where('name', 'events.view')->value('id');
            $roleIds = $eventsViewId
                ? DB::table($pivot)->where('permission_id', $eventsViewId)->pluck('role_id')
                : collect();
            foreach ($roleIds as $roleId) {
                $exists = DB::table($pivot)
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();
                if (! $exists) {
                    DB::table($pivot)->insert([
                        'role_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }

        Cache::forget('permissions:all:names');

        if ($pivot) {
            foreach (DB::table('users')->select('id', 'active_rol_id')->get() as $user) {
                Cache::forget("user:{$user->id}:permissions");
                Cache::forget("user:{$user->id}:permissions:all");
                if ($user->active_rol_id) {
                    Cache::forget("user:{$user->id}:permissions:{$user->active_rol_id}");
                }
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')->where('name', 'campamentos.view')->pluck('id');
        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);
        if ($permissionIds->isNotEmpty() && $pivot) {
            DB::table($pivot)->whereIn('permission_id', $permissionIds)->delete();
        }
        DB::table('permissions')->where('name', 'campamentos.view')->delete();
        if (Schema::hasTable('pages')) {
            DB::table('pages')->where('key', 'campamentos')->delete();
        }
        Cache::forget('permissions:all:names');
    }
};
