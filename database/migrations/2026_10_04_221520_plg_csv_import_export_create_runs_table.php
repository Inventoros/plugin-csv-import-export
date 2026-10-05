<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One import or export: its file, mapping, status, progress and counts.
 * The run history page lists these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_csv_import_export_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('plg_csv_import_export_schedules')->nullOnDelete();
            $table->string('direction', 8);
            $table->string('entity', 32);
            $table->string('format', 8);
            $table->string('status', 16);
            $table->string('original_name', 255)->nullable();
            $table->string('file_path', 255)->nullable();
            $table->json('headers')->nullable();
            $table->json('mapping')->nullable();
            $table->json('options')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('committed_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('held_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->string('message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'created_at'], 'plg_csv_ie_runs_org_created_idx');
            $table->index(['status', 'updated_at'], 'plg_csv_ie_runs_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_csv_import_export_runs');
    }
};
