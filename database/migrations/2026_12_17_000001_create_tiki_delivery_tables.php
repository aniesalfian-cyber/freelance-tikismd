<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'tiki_courier_code')) {
                $table->string('tiki_courier_code', 60)->nullable()->index()->after('nik');
            }
        });

        if (! Schema::hasTable('tiki_drs_batches')) {
            Schema::create('tiki_drs_batches', function (Blueprint $table) {
                $table->id();
                $table->string('drs_number', 100)->unique();
                $table->string('sta_code', 32)->nullable();
                $table->date('drs_date')->index();
                $table->string('tiki_courier_code', 60)->index();
                $table->string('tiki_courier_name', 120);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('source_filename', 255)->nullable();

                $table->unsignedInteger('total_awb')->default(0);
                $table->unsignedInteger('pod_count')->default(0);
                $table->unsignedInteger('dex_count')->default(0);
                $table->unsignedInteger('pending_count')->default(0);
                $table->decimal('pod_rate', 5, 2)->default(0);

                $table->decimal('total_actual_weight', 10, 2)->default(0);
                $table->decimal('total_chargeable_weight', 10, 2)->default(0);
                $table->decimal('total_cod_value', 14, 2)->default(0);
                $table->decimal('total_dfod_value', 14, 2)->default(0);

                $table->timestamp('first_update_at')->nullable();
                $table->timestamp('last_update_at')->nullable();
                $table->unsignedInteger('delivery_span_minutes')->default(0);
                $table->decimal('avg_awb_per_hour', 6, 2)->default(0);

                $table->json('product_breakdown')->nullable();
                $table->json('status_breakdown')->nullable();
                $table->string('performance_grade', 4)->default('C');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'drs_date']);
            });
        }

        if (! Schema::hasTable('tiki_drs_items')) {
            Schema::create('tiki_drs_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tiki_drs_batch_id')->constrained('tiki_drs_batches')->cascadeOnDelete();
                $table->unsignedInteger('line_no')->default(1);
                $table->string('sign_rec_no', 100)->nullable();
                $table->string('track_no', 64)->index();
                $table->string('product', 32)->nullable();
                $table->string('origin', 32)->nullable();
                $table->string('destination', 32)->nullable();
                $table->decimal('actual_weight', 10, 2)->default(0);
                $table->decimal('chargeable_weight', 10, 2)->default(0);
                $table->decimal('cod_value', 14, 2)->default(0);
                $table->decimal('dfod_value', 14, 2)->default(0);
                $table->string('status_code', 32)->index();
                $table->string('status_category', 16)->default('other')->index();
                $table->timestamp('updated_on')->nullable();
                $table->string('last_update_from', 40)->nullable();
                $table->string('receive_by', 120)->nullable();
                $table->timestamps();

                $table->unique(['tiki_drs_batch_id', 'track_no']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tiki_drs_items');
        Schema::dropIfExists('tiki_drs_batches');
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'tiki_courier_code')) {
                $table->dropIndex(['tiki_courier_code']);
                $table->dropColumn('tiki_courier_code');
            }
        });
    }
};
