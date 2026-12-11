<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_visits', function (Blueprint $table) {
            $table->unsignedInteger('distance_m')->nullable()->after('battery_at_check_in');
            $table->boolean('is_remote_checkin')->default(false)->after('distance_m');
        });
    }

    public function down(): void
    {
        Schema::table('field_visits', function (Blueprint $table) {
            $table->dropColumn(['distance_m', 'is_remote_checkin']);
        });
    }
};
