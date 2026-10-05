<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Row-level problems found while validating (dry run) or importing a file.
 * Downloadable as an error report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_csv_import_export_run_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('plg_csv_import_export_runs')->cascadeOnDelete();
            $table->string('phase', 16);
            $table->unsignedInteger('row_number');
            $table->string('field', 64)->nullable();
            $table->string('message', 500);
            $table->json('values')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['run_id', 'phase', 'row_number'], 'plg_csv_ie_err_run_row_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_csv_import_export_run_errors');
    }
};
