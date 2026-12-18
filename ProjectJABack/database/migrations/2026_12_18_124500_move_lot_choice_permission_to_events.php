<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('pages')) {
            return;
        }

        $eventsPageId = DB::table('pages')->where('key', 'events')->value('id');
        $permission = DB::table('permissions')
            ->whereIn('name', ['terrenos.self_assign', 'events.self_assign'])
            ->orderByRaw("name = 'events.self_assign' desc")
            ->first();

        if (! $permission) {
            return;
        }

        DB::table('permissions')->where('id', $permission->id)->update([
            'name' => 'events.self_assign',
            'display_name' => 'Elegir lote',
            'module' => 'events',
            'page_id' => $eventsPageId,
            'action' => 'self_assign',
            'sort_order' => 9,
            'updated_at' => now(),
        ]);

        $duplicateIds = DB::table('permissions')
            ->where('name', 'terrenos.self_assign')
            ->where('id', '!=', $permission->id)
            ->pluck('id');
        if ($duplicateIds->isNotEmpty()) {
            $pivot = Schema::hasTable('permission_role') ? 'permission_role' : null;
            if ($pivot) {
                DB::table($pivot)->whereIn('permission_id', $duplicateIds)->delete();
            }
            DB::table('permissions')->whereIn('id', $duplicateIds)->delete();
        }

        Cache::forget('permissions:all:names');
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'active_rol_id')) {
            $roleIds = DB::table('roles')->whereIn('name', ['director', 'subdirector'])->pluck('id');
            $userIds = DB::table('users')->whereIn('active_rol_id', $roleIds)->pluck('id');
            foreach ($userIds as $userId) {
                Cache::forget("user:{$userId}:permissions");
                Cache::forget("user:{$userId}:permissions:all");
                foreach ($roleIds as $roleId) {
                    Cache::forget("user:{$userId}:permissions:{$roleId}");
                }
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('pages')) {
            return;
        }

        $lugaresPageId = DB::table('pages')->where('key', 'lugares')->value('id');
        DB::table('permissions')->where('name', 'events.self_assign')->update([
            'name' => 'terrenos.self_assign',
            'module' => 'lugares',
            'page_id' => $lugaresPageId,
            'sort_order' => 16,
            'updated_at' => now(),
        ]);
        Cache::forget('permissions:all:names');
    }
};
