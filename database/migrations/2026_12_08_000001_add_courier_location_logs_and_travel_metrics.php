<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_location_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('work_date');
            $table->timestamp('recorded_at');
            $table->decimal('latitude', 10, 8);
            $table->decimal('longitude', 11, 8);
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->unsignedInteger('distance_from_office_meters')->nullable();
            $table->boolean('is_outside_office')->default(false);
            $table->string('source', 30)->default('heartbeat');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'work_date', 'recorded_at'], 'idx_loc_logs_user_date_time');
        });

        Schema::table('geofence_events', function (Blueprint $table) {
            $table->foreignId('origin_outlet_id')->nullable()->after('outlet_id')->constrained('outlets')->nullOnDelete();
            $table->decimal('travel_distance_km', 8, 3)->nullable()->after('dwell_seconds');
            $table->unsignedInteger('travel_duration_minutes')->nullable()->after('travel_distance_km');
        });

        Schema::table('task_assignments', function (Blueprint $table) {
            $table->decimal('travel_distance_km', 8, 3)->nullable()->after('auto_dwell_seconds');
            $table->unsignedInteger('travel_duration_minutes')->nullable()->after('travel_distance_km');
        });

        Schema::table('daily_shift_reports', function (Blueprint $table) {
            $table->decimal('total_travel_distance_km', 8, 3)->default(0)->after('discrepancy_count');
            $table->unsignedInteger('total_travel_duration_minutes')->default(0)->after('total_travel_distance_km');
            $table->unsignedInteger('total_visits_count')->default(0)->after('total_travel_duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('daily_shift_reports', function (Blueprint $table) {
            $table->dropColumn([
                'total_travel_distance_km',
                'total_travel_duration_minutes',
                'total_visits_count',
            ]);
        });

        Schema::table('task_assignments', function (Blueprint $table) {
            $table->dropColumn([
                'travel_distance_km',
                'travel_duration_minutes',
            ]);
        });

        Schema::table('geofence_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('origin_outlet_id');
            $table->dropColumn([
                'travel_distance_km',
                'travel_duration_minutes',
            ]);
        });

        Schema::dropIfExists('courier_location_logs');
    }
};
