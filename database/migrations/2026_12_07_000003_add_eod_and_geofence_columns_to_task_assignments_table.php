<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_assignments', function (Blueprint $table) {
            $table->string('activity_category', 20)->nullable()->after('task_type');
            $table->string('resolution_status', 30)->nullable()->index()->after('status');
            $table->timestamp('auto_checkin_at')->nullable()->after('end_distance_meters');
            $table->timestamp('auto_checkout_at')->nullable()->after('auto_checkin_at');
            $table->unsignedInteger('auto_dwell_seconds')->nullable()->after('auto_checkout_at');
            $table->text('failure_reason')->nullable()->after('cancel_reason');
            $table->foreignId('transferred_to_user_id')->nullable()->after('failure_reason')->constrained('users')->nullOnDelete();
            $table->foreignId('transferred_from_task_id')->nullable()->after('transferred_to_user_id')->constrained('task_assignments')->nullOnDelete();
            $table->text('transfer_notes')->nullable()->after('transferred_from_task_id');
            $table->timestamp('reported_at')->nullable()->after('transfer_notes');
            $table->boolean('has_discrepancy')->default(false)->index()->after('reported_at');
            $table->string('discrepancy_reason', 255)->nullable()->after('has_discrepancy');
        });
    }

    public function down(): void
    {
        Schema::table('task_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transferred_from_task_id');
            $table->dropConstrainedForeignId('transferred_to_user_id');
            $table->dropColumn([
                'activity_category',
                'resolution_status',
                'auto_checkin_at',
                'auto_checkout_at',
                'auto_dwell_seconds',
                'failure_reason',
                'transfer_notes',
                'reported_at',
                'has_discrepancy',
                'discrepancy_reason',
            ]);
        });
    }
};
