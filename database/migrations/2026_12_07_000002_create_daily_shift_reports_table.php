<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_shift_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('report_date')->index();
            $table->timestamp('auto_office_checkout_at')->nullable();
            $table->unsignedInteger('total_tasks')->default(0);
            $table->unsignedInteger('berhasil_count')->default(0);
            $table->unsignedInteger('gagal_count')->default(0);
            $table->unsignedInteger('transfer_count')->default(0);
            $table->unsignedInteger('pickup_kosong_count')->default(0);
            $table->unsignedInteger('discrepancy_count')->default(0);
            $table->boolean('is_late_submission')->default(false);
            $table->text('courier_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('submitted_latitude', 10, 8)->nullable();
            $table->decimal('submitted_longitude', 11, 8)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'report_date'], 'uk_daily_shift_report_user_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_shift_reports');
    }
};
