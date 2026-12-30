<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('data_source_id')->constrained('data_sources')->restrictOnDelete();
            $table->string('filename', 255);
            $table->char('file_hash', 64)->index();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('inserted_rows')->default(0);
            $table->unsignedInteger('revision_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->string('status', 30)->default('completed');
            $table->jsonb('validation_summary')->nullable();
            $table->timestamps();
        });

        Schema::create('trade_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_country_id')->constrained('countries')->restrictOnDelete();
            $table->foreignId('partner_country_id')->constrained('countries')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->smallInteger('year');
            $table->string('trade_type', 10); // export | import
            $table->foreignId('data_source_id')->constrained('data_sources')->restrictOnDelete();
            $table->unsignedBigInteger('current_published_version_id')->nullable()->index();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->unique(
                ['reporter_country_id', 'partner_country_id', 'product_id', 'year', 'trade_type', 'data_source_id'],
                'uq_trade_series_natural_key'
            );

            // Composite indexes for 100,000+ rows filtering & analytics performance
            $table->index(
                ['data_source_id', 'year', 'trade_type', 'reporter_country_id', 'partner_country_id'],
                'idx_trade_series_filter'
            );
            $table->index(
                ['product_id', 'year', 'trade_type'],
                'idx_trade_series_product_year'
            );
            $table->index(
                ['reporter_country_id', 'partner_country_id', 'year'],
                'idx_trade_series_countries_year'
            );
        });

        Schema::create('trade_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_series_id')->constrained('trade_series')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->decimal('value_usd', 18, 2);
            $table->string('change_type', 20)->default('initial'); // initial | revision | duplicate_attempt
            $table->string('status', 30)->default('pending_verification'); // pending_verification | approved | rejected | duplicate_flagged
            $table->boolean('is_published')->default(false);
            $table->text('notes')->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('upload_batch_id')->nullable()->constrained('upload_batches')->nullOnDelete();
            $table->timestamps();

            $table->unique(['trade_series_id', 'version_number'], 'uq_trade_versions_series_ver');
            $table->index(['status', 'created_at'], 'idx_trade_versions_status_created');
            $table->index(['trade_series_id', 'is_published'], 'idx_trade_versions_series_published');
        });

        Schema::table('trade_series', function (Blueprint $table) {
            $table->foreign('current_published_version_id', 'fk_trade_series_published_version')
                ->references('id')
                ->on('trade_versions')
                ->nullOnDelete();
        });

        // PostgreSQL-specific integrity constraints & partial unique index
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE users ADD CONSTRAINT chk_users_role CHECK (role IN ('operator', 'verifikator', 'viewer'))");
            DB::statement("ALTER TABLE trade_series ADD CONSTRAINT chk_trade_series_type CHECK (trade_type IN ('export', 'import'))");
            DB::statement('ALTER TABLE trade_series ADD CONSTRAINT chk_trade_series_year CHECK (year BETWEEN 1900 AND 2100)');
            DB::statement('ALTER TABLE trade_series ADD CONSTRAINT chk_trade_series_diff_countries CHECK (reporter_country_id <> partner_country_id)');
            DB::statement('ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_value_nonneg CHECK (value_usd >= 0)');
            DB::statement("ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_change_type CHECK (change_type IN ('initial', 'revision', 'duplicate_attempt'))");
            DB::statement("ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_status CHECK (status IN ('pending_verification', 'approved', 'rejected', 'duplicate_flagged'))");
            DB::statement('ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_no_self_approve CHECK (verified_by IS NULL OR verified_by <> submitted_by)');
            DB::statement("ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_rejection_reason CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0))");
            DB::statement("ALTER TABLE trade_versions ADD CONSTRAINT chk_trade_versions_published_approved CHECK (is_published = FALSE OR status = 'approved')");
            DB::statement('CREATE UNIQUE INDEX uq_trade_versions_one_published ON trade_versions (trade_series_id) WHERE is_published = TRUE');
            DB::statement('CREATE INDEX idx_trade_series_published_not_null ON trade_series (current_published_version_id) WHERE current_published_version_id IS NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::table('trade_series', function (Blueprint $table) {
            $table->dropForeign('fk_trade_series_published_version');
        });
        Schema::dropIfExists('trade_versions');
        Schema::dropIfExists('trade_series');
        Schema::dropIfExists('upload_batches');
    }
};
