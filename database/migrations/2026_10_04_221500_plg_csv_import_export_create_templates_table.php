<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved column mappings: which file column feeds which field of an entity,
 * plus the import options, reusable for repeat imports of the same layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_csv_import_export_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entity', 32);
            $table->string('name', 120);
            $table->json('mapping');
            $table->json('options')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'entity', 'name'], 'plg_csv_ie_tpl_org_entity_name_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_csv_import_export_templates');
    }
};
