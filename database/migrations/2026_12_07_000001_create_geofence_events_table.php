<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geofence_events', function (Blueprint $table) {
            $table->id();
            $table->string('client_event_uuid', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->foreignId('task_assignment_id')->nullable()->constrained('task_assignments')->nullOnDelete();
            $table->date('work_date')->index();
            $table->string('event_type', 40)->index();
            $table->timestamp('recorded_at');
            $table->timestamp('synced_at');
            $table->decimal('latitude', 10, 8);
            $table->decimal('longitude', 11, 8);
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->unsignedInteger('distance_meters')->default(0);
            $table->unsignedInteger('radius_meters_snapshot')->default(50);
            $table->unsignedBigInteger('related_checkin_event_id')->nullable()->index();
            $table->unsignedInteger('dwell_seconds')->nullable();
            $table->boolean('is_offline_queued')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'work_date', 'event_type'], 'idx_geo_user_date_type');
            $table->index(['user_id', 'outlet_id', 'work_date'], 'idx_geo_user_outlet_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geofence_events');
    }
};
