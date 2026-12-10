<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gaps the Awaan POS study named after the first field release: battery level
 * on check-in, a "session revoked" signal for lost-phone wipes, invoice print
 * tracking, and the cashier role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_visits', function (Blueprint $table) {
            $table->unsignedTinyInteger('battery_at_check_in')->nullable();
        });

        // Token ids removed by "revoke sessions". A deleted token is otherwise
        // indistinguishable from one that never existed, so the app could not tell
        // a wiped phone from a mistyped login.
        Schema::create('revoked_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('token_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('revoked_at');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('first_printed_at')->nullable();
            $table->timestamp('last_printed_at')->nullable();
            $table->unsignedSmallInteger('print_count')->default(0);
        });

        $now = now();
        DB::table('roles')->insertOrIgnore([
            'name' => 'cashier', 'guard_name' => 'web', 'display_name' => 'كاشير',
            'description' => 'يبيع على الكاشير ويحصّل المبالغ ويطبع الفواتير',
            'color' => '#0d9488', 'is_active' => true, 'is_system' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $roleId = DB::table('roles')->where('name', 'cashier')->where('guard_name', 'web')->value('id');
        foreach (['dashboard.view', 'sales.view', 'sales.create', 'field.collect'] as $name) {
            $permId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if ($roleId && $permId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permId, 'role_id' => $roleId]);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'cashier')->where('guard_name', 'web')->value('id');
        if ($roleId) {
            DB::table('role_has_permissions')->where('role_id', $roleId)->delete();
            DB::table('model_has_roles')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['first_printed_at', 'last_printed_at', 'print_count']));
        Schema::dropIfExists('revoked_sessions');
        Schema::table('field_visits', fn (Blueprint $t) => $t->dropColumn('battery_at_check_in'));
    }
};
