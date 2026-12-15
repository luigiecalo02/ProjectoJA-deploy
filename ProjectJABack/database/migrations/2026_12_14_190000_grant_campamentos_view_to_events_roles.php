<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);
        if (! $pivot) {
            return;
        }

        $eventsViewId = DB::table('permissions')->where('name', 'events.view')->value('id');
        $campamentosViewId = DB::table('permissions')->where('name', 'campamentos.view')->value('id');
        if (! $eventsViewId || ! $campamentosViewId) {
            return;
        }

        $roleIds = DB::table($pivot)->where('permission_id', $eventsViewId)->pluck('role_id');
        foreach ($roleIds as $roleId) {
            $exists = DB::table($pivot)
                ->where('role_id', $roleId)
                ->where('permission_id', $campamentosViewId)
                ->exists();
            if (! $exists) {
                DB::table($pivot)->insert([
                    'role_id' => $roleId,
                    'permission_id' => $campamentosViewId,
                ]);
            }
        }

        Cache::forget('permissions:all:names');
        foreach (DB::table('users')->select('id', 'active_rol_id')->get() as $user) {
            Cache::forget("user:{$user->id}:permissions");
            Cache::forget("user:{$user->id}:permissions:all");
            if ($user->active_rol_id) {
                Cache::forget("user:{$user->id}:permissions:{$user->active_rol_id}");
            }
        }
    }

    public function down(): void
    {
        // Los permisos concedidos a roles con events.view se conservan.
    }
};
