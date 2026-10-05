<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled exports: an entity exported daily or weekly, mailed to
 * recipients or written to a filesystem disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_csv_import_export_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('entity', 32);
            $table->string('format', 8);
            $table->string('frequency', 16);
            $table->unsignedTinyInteger('day_of_week')->nullable();
            $table->string('time_of_day', 5);
            $table->string('destination', 16);
            $table->json('recipients')->nullable();
            $table->string('disk', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->string('last_message', 255)->nullable();
            $table->timestamps();

            $table->index(['is_active', 'next_run_at'], 'plg_csv_ie_sched_due_idx');
            $table->index('organization_id', 'plg_csv_ie_sched_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_csv_import_export_schedules');
    }
};
