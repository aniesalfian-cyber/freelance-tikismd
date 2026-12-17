<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'tiki_courier_code')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('tiki_courier_code', 50)->nullable()->after('nik');
                $table->index('tiki_courier_code');
            });
        }

        Schema::create('tiki_drs_imports', function (Blueprint $table) {
            $table->id();
            $table->string('drs_number', 80)->unique();
            $table->string('sta_code', 32)->nullable()->index();
            $table->date('drs_date')->index();
            $table->string('tiki_courier_code', 50)->nullable()->index();
            $table->string('tiki_courier_name', 120);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('total_resi')->default(0);
            $table->unsignedInteger('pod_count')->default(0);
            $table->unsignedInteger('dex_count')->default(0);
            $table->unsignedInteger('other_status_count')->default(0);
            $table->decimal('success_rate', 5, 2)->default(0);
            $table->decimal('total_actual_weight', 10, 2)->default(0);
            $table->decimal('total_chargeable_weight', 10, 2)->default(0);
            $table->decimal('total_cod_value', 14, 2)->default(0);
            $table->decimal('total_dfod_value', 14, 2)->default(0);
            $table->timestamp('first_update_at')->nullable();
            $table->timestamp('last_update_at')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_filename', 255)->nullable();
            $table->timestamps();

            $table->index(['drs_date', 'user_id']);
        });

        Schema::create('tiki_drs_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tiki_drs_import_id')->constrained('tiki_drs_imports')->cascadeOnDelete();
            $table->unsignedInteger('row_number')->default(0);
            $table->string('sign_rec_no', 80)->nullable();
            $table->string('track_no', 50)->index();
            $table->string('product', 24)->nullable();
            $table->string('origin', 32)->nullable();
            $table->string('destination', 32)->nullable();
            $table->decimal('actual_weight', 8, 2)->default(0);
            $table->decimal('chargeable_weight', 8, 2)->default(0);
            $table->decimal('cod_value', 14, 2)->default(0);
            $table->decimal('dfod_value', 14, 2)->default(0);
            $table->string('status_code', 32)->index();
            $table->string('status_category', 16)->default('other')->index();
            $table->timestamp('updated_on')->nullable();
            $table->string('last_update_from', 32)->nullable();
            $table->string('receive_by', 120)->nullable();
            $table->timestamps();

            $table->unique(['tiki_drs_import_id', 'track_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiki_drs_items');
        Schema::dropIfExists('tiki_drs_imports');

        if (Schema::hasColumn('users', 'tiki_courier_code')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['tiki_courier_code']);
                $table->dropColumn('tiki_courier_code');
            });
        }
    }
};
