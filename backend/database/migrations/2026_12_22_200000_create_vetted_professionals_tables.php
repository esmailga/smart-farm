<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doctors and engineers the platform vets and provides to organizations: each one's profile
 * and permission limit, the link from a membership to the profile it came from, and the
 * organizations' requests for a doctor or an engineer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vetted_professionals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('type', 16);                       // agri_doctor | agri_engineer
            $table->string('status', 16)->default('active');  // active | withdrawn
            $table->jsonb('permissions');                     // the most they may do in any organization
            $table->string('region')->nullable();
            $table->jsonb('languages')->nullable();
            $table->text('specialties')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('vetted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('vetted_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamps();

            $table->index(['type', 'status']);
        });

        Schema::table('organization_user', function (Blueprint $table) {
            $table->foreignUuid('vetted_professional_id')->nullable()->after('membership_type')
                ->constrained('vetted_professionals')->nullOnDelete();
        });

        Schema::create('professional_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('status', 24)->default('open');
            $table->jsonb('farm_ids');
            $table->string('crops')->nullable();
            $table->text('details');
            $table->jsonb('needs')->nullable();               // engineer requests: irrigation, fertilization, ...
            $table->jsonb('health_case_ids')->nullable();     // doctor requests: cases to look at
            $table->string('urgency', 16)->default('normal');
            $table->string('language', 8)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('vetted_professional_id')->nullable()->constrained('vetted_professionals')->nullOnDelete();
            $table->foreignUuid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->text('owner_note')->nullable();           // why a replacement or release was asked for
            $table->text('platform_note')->nullable();        // why the platform declined
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['status', 'type']);
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_requests');
        Schema::table('organization_user', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vetted_professional_id');
        });
        Schema::dropIfExists('vetted_professionals');
    }
};
