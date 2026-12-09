<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Backend for the Awaan POS field-visits module (ERP-19 to ERP-25) plus
 * two-factor columns: visit plans and routes, new-customer approval, field
 * return requests, consented location trail, proof of delivery, the roles
 * that go with them, and the permissions that guard them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('approval_status', 20)->default('approved')->index();
            $table->foreignId('approval_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approval_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approval_decided_at')->nullable();
            $table->string('approval_note', 500)->nullable();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->timestamp('location_consent_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->timestamp('device_created_at')->nullable();
        });

        Schema::create('field_routes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday')->nullable(); // 0 = Sunday
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('field_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('route_id')->nullable()->constrained('field_routes')->nullOnDelete();
            $table->date('planned_date')->index();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->string('status', 20)->default('planned'); // planned|in_progress|completed|skipped
            $table->timestamp('check_in_at')->nullable();
            $table->decimal('check_in_lat', 10, 7)->nullable();
            $table->decimal('check_in_lng', 10, 7)->nullable();
            $table->decimal('check_in_accuracy', 8, 2)->nullable();
            $table->timestamp('device_check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->decimal('check_out_lat', 10, 7)->nullable();
            $table->decimal('check_out_lng', 10, 7)->nullable();
            $table->timestamp('device_check_out_at')->nullable();
            $table->string('outcome', 30)->nullable(); // ordered|no_order|closed|collected|follow_up|other
            $table->text('outcome_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'planned_date']);
        });

        Schema::create('field_visit_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_visit_id')->constrained('field_visits')->cascadeOnDelete();
            $table->string('path');
            $table->string('caption')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();
        });

        Schema::create('field_return_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index(); // pending|approved|rejected
            $table->string('reason', 500)->nullable();
            $table->json('items'); // [{product_id, quantity, note}]
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
            $table->timestamp('device_created_at')->nullable();
            $table->timestamps();
        });

        Schema::create('field_location_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->timestamp('recorded_at')->useCurrent();
            $table->timestamp('device_recorded_at')->nullable();

            $table->index(['employee_id', 'recorded_at']);
        });

        Schema::create('delivery_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('recipient_name');
            $table->string('signature_path')->nullable();
            $table->string('photo_path')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('delivered_at');
            $table->timestamp('device_delivered_at')->nullable();
            $table->timestamps();
        });

        $this->seedRolesAndPermissions();
    }

    private function seedRolesAndPermissions(): void
    {
        $now = now();

        $permissions = [
            'credit.override' => ['اعتماد تجاوز حد الائتمان', 'sales'],
            'field.approvals.manage' => ['الموافقة على العملاء الجدد من الميدان', 'field'],
            'field.team.view' => ['شاشة الفريق الميداني وإبطال الجلسات', 'field'],
            'field.returns.review' => ['مراجعة طلبات المرتجعات الميدانية', 'field'],
            'field.collect' => ['تحصيل المبالغ من الميدان', 'field'],
            'field.deliver' => ['تسليم الطلبات وإثبات الاستلام', 'field'],
        ];

        foreach ($permissions as $name => [$display, $module]) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name, 'guard_name' => 'web', 'display_name' => $display, 'module' => $module,
                'description' => $display, 'is_active' => true, 'is_system' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([
            'collector' => ['محصّل', 'يحصّل المبالغ من العملاء ميدانياً'],
            'driver' => ['سائق', 'يسلّم الطلبات ويسجّل إثبات الاستلام'],
        ] as $name => [$display, $description]) {
            DB::table('roles')->insertOrIgnore([
                'name' => $name, 'guard_name' => 'web', 'display_name' => $display, 'description' => $description,
                'color' => '#0d9488', 'is_active' => true, 'is_system' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $grants = [
            'master' => array_keys($permissions),
            'admin' => array_keys($permissions),
            'manager' => ['credit.override', 'field.approvals.manage', 'field.team.view', 'field.returns.review'],
            'accountant' => ['field.returns.review'],
            'collector' => ['field.collect'],
            'driver' => ['field.deliver'],
        ];

        foreach ($grants as $role => $names) {
            $roleId = DB::table('roles')->where('name', $role)->where('guard_name', 'web')->value('id');
            if (! $roleId) {
                continue;
            }
            foreach ($names as $name) {
                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_proofs');
        Schema::dropIfExists('field_location_pings');
        Schema::dropIfExists('field_return_requests');
        Schema::dropIfExists('field_visit_photos');
        Schema::dropIfExists('field_visits');
        Schema::dropIfExists('field_routes');

        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropColumn('device_created_at'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'password_changed_at']));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('location_consent_at'));
        Schema::table('customers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('approval_requested_by');
            $t->dropConstrainedForeignId('approval_decided_by');
            $t->dropColumn(['approval_status', 'approval_decided_at', 'approval_note']);
        });

        $names = ['credit.override', 'field.approvals.manage', 'field.team.view', 'field.returns.review', 'field.collect', 'field.deliver'];
        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        DB::table('roles')->whereIn('name', ['collector', 'driver'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
