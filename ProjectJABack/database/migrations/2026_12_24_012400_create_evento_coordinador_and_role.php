<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evento_coordinador')) {
            Schema::create('evento_coordinador', function (Blueprint $table) {
                $table->id();
                $table->foreignId('evento_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['evento_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $pageId = DB::table('pages')->where('key', 'events')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'events.review_enrollments')->value('id');
        if ($permissionId) {
            DB::table('permissions')->where('id', $permissionId)->update([
                'display_name' => 'Revisar inscripciones',
                'module' => 'events',
                'page_id' => $pageId,
                'action' => 'review_enrollments',
                'sort_order' => 10,
                'updated_at' => $now,
            ]);
            $permissionId = (int) $permissionId;
        } elseif ($pageId) {
            $permissionId = (int) DB::table('permissions')->insertGetId([
                'name' => 'events.review_enrollments',
                'display_name' => 'Revisar inscripciones',
                'module' => 'events',
                'page_id' => $pageId,
                'action' => 'review_enrollments',
                'sort_order' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $permissionId = 0;
        }

        $roleId = DB::table('roles')->where('name', 'coordinador')->value('id');
        if ($roleId) {
            DB::table('roles')->where('id', $roleId)->update([
                'display_name' => 'Coordinador',
                'description' => 'Revisa inscripciones y abonos de los eventos asignados',
                'is_system' => true,
                'is_super' => false,
                'estado' => true,
                'sort_order' => 12,
                'updated_at' => $now,
            ]);
            $roleId = (int) $roleId;
        } else {
            $roleId = (int) DB::table('roles')->insertGetId([
                'name' => 'coordinador',
                'display_name' => 'Coordinador',
                'description' => 'Revisa inscripciones y abonos de los eventos asignados',
                'is_system' => true,
                'is_super' => false,
                'estado' => true,
                'sort_order' => 12,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $pivot = Schema::hasTable('permission_role')
            ? 'permission_role'
            : (Schema::hasTable('role_permission') ? 'role_permission' : null);

        if (! $pivot || ! $roleId) {
            return;
        }

        $permissionNames = [
            'dashboard.view',
            'events.view',
            'campamentos.view',
            'seguros_consulta.view',
            'events.review_enrollments',
        ];
        $permissionIds = DB::table('permissions')
            ->whereIn('name', $permissionNames)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($permissionId) {
            $permissionIds[] = $permissionId;
            $permissionIds = array_values(array_unique($permissionIds));
        }

        foreach ($permissionIds as $id) {
            $exists = DB::table($pivot)
                ->where('role_id', $roleId)
                ->where('permission_id', $id)
                ->exists();
            if (! $exists) {
                DB::table($pivot)->insert([
                    'role_id' => $roleId,
                    'permission_id' => $id,
                ]);
            }
        }

        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');
        if ($permissionId && $adminRoleId) {
            $exists = DB::table($pivot)
                ->where('role_id', $adminRoleId)
                ->where('permission_id', $permissionId)
                ->exists();
            if (! $exists) {
                DB::table($pivot)->insert([
                    'role_id' => (int) $adminRoleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('evento_coordinador');
    }
};
