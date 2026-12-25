<?php

namespace Database\Seeders;

use App\Models\Feature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

/**
 * Read-only demo account used to showcase the dashboard section.
 *
 *   email:    demo@bahsas.demo
 *   password: demo1234
 *
 * The `demo` role holds every *.view permission only — no create/edit/delete —
 * so the server Gate refuses any write even if the UI exposes one. It is not an
 * is_admin account and holds neither master nor admin, so it is never treated
 * as a super admin. Safe to run repeatedly (updateOrInsert / updateOrCreate).
 */
class DemoUserSeeder extends Seeder
{
    public const EMAIL = 'demo@bahsas.demo';
    public const PASSWORD = 'demo1234';

    public function run(): void
    {
        DB::table('roles')->updateOrInsert(
            ['name' => 'demo'],
            [
                'display_name' => 'حساب تجريبي (قراءة فقط)',
                'description' => 'عرض لوحة التحكم والبيانات دون أي تعديل',
                'is_active' => true,
                'guard_name' => 'web',
                'is_system' => true,
                'color' => '#64748b',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::where('name', 'demo')->first();

        // Read-only: every permission whose name ends in `.view`.
        $viewPermissions = Permission::where('name', 'like', '%.view')->pluck('name')->all();
        $role?->syncPermissions($viewPermissions);

        // Let the demo browse the whole (read-only) UI: attach every enabled feature.
        $enabledFeatureIds = Feature::where('is_enabled', true)->pluck('id')->all();
        $role?->features()->syncWithoutDetaching($enabledFeatureIds);

        User::updateOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'Demo',
                'password' => Hash::make(self::PASSWORD),
                'is_admin' => 0,
                'role_id' => $role?->id,
                'email_verified_at' => now(),
                'remember_token' => null,
            ]
        );

        $this->command?->info('Demo read-only account ready: ' . self::EMAIL . ' / ' . self::PASSWORD);
    }
}
