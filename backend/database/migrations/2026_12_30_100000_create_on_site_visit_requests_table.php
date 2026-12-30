<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * On-site visit requests from organizations for platform-provided plant protection engineers
 * (agricultural doctors) and agricultural engineers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('on_site_visit_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained('land_units')->nullOnDelete();
            $table->foreignUuid('health_case_id')->nullable()->constrained('health_cases')->nullOnDelete();
            $table->string('type', 16);                       // agri_doctor | agri_engineer
            $table->string('status', 24)->default('open');    // open | scheduled | completed | declined | cancelled
            $table->string('urgency', 16)->default('normal'); // normal | urgent
            $table->date('preferred_date');
            $table->string('preferred_time', 16)->default('anytime'); // morning | afternoon | anytime
            $table->text('details');
            $table->jsonb('needs')->nullable();               // engineer visits: irrigation, fertilization, ...
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('language', 8)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('preferred_professional_id')->nullable()->constrained('vetted_professionals')->nullOnDelete();
            $table->foreignUuid('vetted_professional_id')->nullable()->constrained('vetted_professionals')->nullOnDelete();
            $table->timestamp('scheduled_for')->nullable();
            $table->foreignUuid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('visit_summary')->nullable();
            $table->text('platform_note')->nullable();
            $table->text('org_note')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['farm_id', 'status']);
            $table->index(['status', 'type']);
            $table->index(['vetted_professional_id', 'status']);
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('on_site_visit_requests');
    }
};
