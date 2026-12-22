<?php

use Database\Seeders\BillingSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A list of image uploads, so that the same picture used in two places is noticed. Photo sizes of fruit measurements (case and note photos already have theirs), and the
 * photo storage limit on every package: unlimited until the platform admin sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fruit_measurements', function (Blueprint $table) {
            $table->unsignedBigInteger('photo_size')->nullable();
        });
        Schema::create('image_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('use', 40);
            $table->string('place');
            $table->string('disk', 40);
            $table->string('path');
            $table->char('original_hash', 64)->index();
            $table->char('hash', 64)->index();
            $table->foreignUuid('repeats_id')->nullable()->index();
            $table->timestamps();
            $table->index(['disk', 'path']);
        });
        DB::statement('ALTER TABLE image_uploads ADD COLUMN fingerprint bit(256)');
        Schema::table('image_uploads', fn (Blueprint $table) => $table->foreign('repeats_id')->references('id')->on('image_uploads')->nullOnDelete());
        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->boolean('receipt_duplicate')->default(false);
        });
        $disk = Storage::disk((string) config('filesystems.default'));
        DB::table('fruit_measurements')->whereNotNull('photo_path')->select(['id', 'photo_path'])
            ->chunkById(200, function ($rows) use ($disk): void {
                foreach ($rows as $row) {
                    if ($disk->exists($row->photo_path)) {
                        DB::table('fruit_measurements')->where('id', $row->id)->update(['photo_size' => $disk->size($row->photo_path)]);
                    }
                }
            });

        // A fresh install seeds everything after migrating.
        if (! DB::table('features')->exists()) {
            return;
        }
        app(BillingSeeder::class)->run();
        $feature = DB::table('features')->where('code', 'limits.max_photo_storage_mb')->value('id');
        $listed = DB::table('package_features')->where('feature_id', $feature)->pluck('package_id');
        foreach (DB::table('packages')->whereNotIn('id', $listed)->pluck('id') as $package) {
            DB::table('package_features')->insert([
                'id' => (string) Str::uuid7(), 'package_id' => $package, 'feature_id' => $feature,
                'enabled' => true, 'limit_value' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('payment_submissions', fn (Blueprint $table) => $table->dropColumn('receipt_duplicate'));
        Schema::table('fruit_measurements', fn (Blueprint $table) => $table->dropColumn('photo_size'));
        Schema::dropIfExists('image_uploads');
    }
};
