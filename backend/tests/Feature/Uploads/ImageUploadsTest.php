<?php

namespace Tests\Feature\Uploads;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCasePhoto;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\CropResource\Pages\EditCrop as AdminEditCrop;
use App\Filament\Org\Resources\CropResource\Pages\CreateCrop as OrgCreateCrop;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\HealthCaseResource\RelationManagers\LabSamplesRelationManager;
use App\Filament\Org\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Models\User;
use App\Support\Uploads\ImageFingerprint;
use App\Support\Uploads\ImageUpload;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ImageUploadsTest extends TestCase
{
    private const SVG = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Storage::fake(config('filesystems.default'));
        Storage::fake('public');
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->worker = $this->memberOf($this->organization, Role::Worker);
        $this->farm->users()->attach($this->worker->id, ['id' => (string) str()->uuid7()]);
        $this->subscribe($this->farm, 'basic', ['agri_doctor']);
    }

    /** A JPEG as phones save them: sideways, with the place it was taken. */
    private static function phonePhoto(int $width, int $height): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($width, $height));
        $jpeg = (string) ob_get_clean();
        $entry = fn (int $tag, int $type, int $count, string $value) => pack('vvV', $tag, $type, $count).str_pad($value, 4, "\0");
        // Orientation 6 (turn right) and a GPS block with a latitude reference.
        $tiff = "II*\0".pack('V', 8)
            .pack('v', 2).$entry(0x0112, 3, 1, pack('v', 6)).$entry(0x8825, 4, 1, pack('V', 38)).pack('V', 0)
            .pack('v', 1).$entry(0x0001, 2, 2, "N\0").pack('V', 0);
        $exif = "Exif\0\0".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
    }

    private function report(array $photos, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->owner)->postJson("/farms/{$this->farm->id}/cases", [
            'target' => 'area', 'land_unit_id' => $this->area(), 'severity' => 'low', 'description' => 'x', 'photos' => $photos,
        ]);
    }

    private ?string $area = null;

    private function area(): string
    {
        return $this->area ??= $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/land-units", [
            'type' => 'block', 'name' => 'A',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[44.199, 15.349], [44.201, 15.349], [44.201, 15.351], [44.199, 15.351], [44.199, 15.349]]]],
        ])->assertCreated()->json('land_unit.id');
    }

    private function photo(string $name = 'a.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 300, 200);
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function storageLimit(?int $mb): void
    {
        $feature = Feature::query()->where('code', 'limits.max_photo_storage_mb')->firstOrFail();
        Package::query()->where('code', 'basic')->firstOrFail()->featureValues()
            ->updateOrCreate(['feature_id' => $feature->id], ['enabled' => true, 'limit_value' => $mb]);
        app(Entitlements::class)->flush();
    }

    #[Test]
    public function photos_are_shrunk_turned_upright_and_lose_their_gps_location(): void
    {
        $original = self::phonePhoto(3000, 1500);
        $this->assertArrayHasKey('GPSLatitudeRef', exif_read_data('data://image/jpeg;base64,'.base64_encode($original)));

        $this->report([UploadedFile::fake()->createWithContent('phone.jpg', $original)])->assertRedirect();

        $photo = HealthCasePhoto::query()->firstOrFail();
        $saved = (string) Storage::disk($photo->disk)->get($photo->path);
        $this->assertSame([800, 1600], array_slice(getimagesizefromstring($saved), 0, 2));
        $this->assertStringNotContainsStringIgnoringCase('exif', $saved);
        $this->assertSame(strlen($saved), $photo->size);
    }

    #[Test]
    public function a_see_through_png_keeps_its_background(): void
    {
        $image = imagecreatetruecolor(2400, 100);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $stored = app(ImageUploads::class)->storeOne(UploadedFile::fake()->createWithContent('a.png', (string) ob_get_clean()), 'x', ImageUse::CasePhoto, $this->owner, 'photo');

        $saved = imagecreatefromstring((string) Storage::disk($stored->disk)->get($stored->path));
        $this->assertSame(1600, imagesx($saved));
        $this->assertSame(127, imagecolorsforindex($saved, imagecolorat($saved, 5, 5))['alpha']);
    }

    #[Test]
    public function files_that_are_not_photos_are_refused(): void
    {
        $this->report([UploadedFile::fake()->createWithContent('a.svg', self::SVG)])->assertUnprocessable()->assertJsonValidationErrors('photos.0');
        $this->report([UploadedFile::fake()->createWithContent('a.jpg', self::SVG)])->assertUnprocessable()->assertJsonValidationErrors('photos');
        // Starts like a JPEG, is not one.
        $this->report([UploadedFile::fake()->createWithContent('a.jpg', "\xFF\xD8\xFF\xE0\0\x10JFIF\0<?php echo 1;")])
            ->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertSame(0, HealthCase::query()->withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk(config('filesystems.default'))->allFiles('case-photos'));
    }

    #[Test]
    public function a_report_takes_two_photos_at_most(): void
    {
        $this->report([$this->photo(), $this->photo(), $this->photo()])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->report([$this->photo(), $this->photo()])->assertRedirect();
        $this->assertSame(2, HealthCasePhoto::query()->count());
    }

    #[Test]
    #[DataProvider('locales')]
    public function each_person_can_upload_35_images_an_hour(string $locale): void
    {
        app()->setLocale($locale);
        $uploads = app(ImageUploads::class);
        for ($i = 0; $i < 17; $i++) {
            $uploads->store([$this->photo(), $this->photo()], 'x', ImageUse::CasePhoto, $this->owner, 'photos');
        }
        try {
            $uploads->store([$this->photo(), $this->photo()], 'x', ImageUse::CasePhoto, $this->owner, 'photos');
            $this->fail('More than 35 images were taken.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('35', $e->errors()['photos'][0]);
            $this->assertStringNotContainsString('messages.', $e->errors()['photos'][0]);
        }
        $uploads->storeOne($this->photo(), 'x', ImageUse::CasePhoto, $this->owner, 'photo'); // the 35th
        $uploads->storeOne($this->photo(), 'x', ImageUse::CasePhoto, $this->worker, 'photo'); // someone else

        $this->travel(61)->minutes();
        $this->assertNotNull($uploads->storeOne($this->photo(), 'x', ImageUse::CasePhoto, $this->owner, 'photo'));
    }

    #[Test]
    public function the_farm_photo_storage_follows_its_package(): void
    {
        $this->report([$this->photo()])->assertRedirect(); // no limit set
        HealthCasePhoto::query()->update(['size' => 2 * 1024 * 1024 - 10]);

        $this->storageLimit(2);
        $this->report([$this->photo()])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertSame(1, HealthCase::query()->withoutGlobalScopes()->count());

        $this->storageLimit(3);
        $this->report([$this->photo()])->assertRedirect();

        // Another farm has its own storage.
        $this->assertSame(0, app(ImageUploads::class)->usedBytes($this->farmFor($this->organization)));
    }

    #[Test]
    public function an_svg_receipt_is_refused_and_an_old_one_is_only_downloaded(): void
    {
        $basic = Package::query()->where('code', 'basic')->firstOrFail();
        $basic->forceFill(['price_monthly' => 30000])->save();
        $farm = $this->farmFor($this->organization);
        $invoice = app(SubscriptionBilling::class)->order($farm, $basic, [], BillingCycle::Monthly, $this->owner);

        $this->enterPanel($this->owner);
        $data = ['amount' => 30000, 'method' => 'bank_transfer', 'paid_on' => now()->toDateString()];
        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('pay', [...$data, 'receipt' => UploadedFile::fake()->createWithContent('r.svg', self::SVG)])
            ->assertHasActionErrors(['receipt']);
        $this->assertSame(0, $invoice->payments()->count());

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('pay', [...$data, 'receipt' => $this->photo('r.jpg')])->assertHasNoActionErrors();
        $payment = $invoice->payments()->firstOrFail();
        tenancy()->end();
        $this->get(route('billing.payments.receipt', $payment))->assertOk()
            ->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');

        Storage::disk(config('filesystems.default'))->put('old.svg', self::SVG);
        $payment->forceFill(['receipt_path' => 'old.svg'])->save();
        $response = $this->get(route('billing.payments.receipt', $payment))->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    #[Test]
    public function the_same_receipt_on_another_payment_is_flagged_for_the_admin(): void
    {
        $basic = Package::query()->where('code', 'basic')->firstOrFail();
        $basic->forceFill(['price_monthly' => 30000])->save();
        $order = fn () => app(SubscriptionBilling::class)->order($this->farmFor($this->organization), $basic, [], BillingCycle::Monthly, $this->owner);
        $data = ['amount' => 30000, 'method' => 'bank_transfer', 'paid_on' => now()->toDateString()];
        $bytes = (string) $this->photo()->get();
        $receipt = fn () => UploadedFile::fake()->createWithContent('r.jpg', $bytes);
        $payments = app(Payments::class);

        [$first, $second] = [$order(), $order()];
        $this->assertFalse($payments->submit($first, [...$data, 'amount' => 20000], $this->owner, $receipt())->refresh()->receipt_duplicate);
        $this->assertTrue($payments->submit($first, [...$data, 'amount' => 10000], $this->owner, $receipt())->refresh()->receipt_duplicate, 'one receipt for two payments of one invoice');
        $this->assertTrue($payments->submit($second, $data, $this->owner, $receipt())->refresh()->receipt_duplicate);

        // Cancelled in the meantime: nothing is kept.
        $stale = $second->fresh();
        $second->forceFill(['status' => 'cancelled'])->save();
        $files = count(Storage::disk(config('filesystems.default'))->allFiles('payment-receipts'));
        try {
            $payments->submit($stale, $data, $this->owner, $receipt());
            $this->fail('A cancelled invoice took a receipt.');
        } catch (ValidationException) {
            $this->assertCount($files, Storage::disk(config('filesystems.default'))->allFiles('payment-receipts'));
        }
    }

    /** A receipt from a bank app, as a picture. */
    private static function receipt(string $reference, int $width = 1080, int $quality = 90): string
    {
        $image = imagecreatetruecolor(1080, 1800);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagefilledrectangle($image, 0, 0, 1080, 260, 0x0A6E4F);
        $line = imagecreatetruecolor(9 * strlen($reference), 15);
        imagefill($line, 0, 0, 0xFFFFFF);
        imagestring($line, 5, 0, 0, $reference, 0);
        imagecopyresampled($image, $line, 100, 600, 0, 0, imagesx($line) * 4, 60, imagesx($line), 15);
        $small = imagecreatetruecolor($width, (int) round(1800 * $width / 1080));
        imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), 1080, 1800);
        ob_start();
        imagejpeg($small, null, $quality);

        return (string) ob_get_clean();
    }

    #[Test]
    public function the_same_picture_is_recognised_after_resaving_but_not_a_receipt_with_another_number(): void
    {
        $saved = self::receipt('TRX 884213377');
        $this->assertTrue(ImageFingerprint::same($saved, self::receipt('TRX 884213377', 800, 70)));
        $this->assertFalse(ImageFingerprint::same($saved, self::receipt('TRX 884218377')));

        $store = fn (string $bytes, string $place) => app(ImageUploads::class)->storeOne(
            UploadedFile::fake()->createWithContent('r.jpg', $bytes), $place, ImageUse::Receipt, $this->owner, 'receipt',
        )->reused;
        $this->assertFalse($store($saved, 'a'));
        $this->assertFalse($store(self::receipt('TRX 884218377'), 'b'));
        $this->assertTrue($store(self::receipt('TRX 884213377', 800, 70), 'c'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function an_image_used_in_another_place_warns_the_platform_admin(string $locale): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'locale' => $locale]);
        $photo = fn () => UploadedFile::fake()->createWithContent('a.jpg', self::receipt('leaf'));

        // Twice in one report is one place.
        $this->report([$photo(), $photo()])->assertRedirect();
        $this->assertSame(0, $admin->notifications()->count());

        $this->report([$photo()])->assertRedirect();
        $this->assertSame(2, HealthCase::query()->withoutGlobalScopes()->count(), 'the upload is still accepted');
        $this->assertSame(1, $admin->notifications()->count());
        $text = json_encode($admin->notifications()->first()->data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($this->farm->name, $text);
        $this->assertStringNotContainsString('uploads.', $text);

        $upload = ImageUpload::query()->whereNotNull('repeats_id')->sole();
        $this->actingAs($this->owner)->get(route('image-uploads.show', $upload))->assertForbidden();
        $this->actingAs($admin)->get(route('image-uploads.show', $upload))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get("/admin/image-uploads?lang={$locale}")->assertOk()->assertSee(route('image-uploads.show', $upload->repeats_id), false)
            ->assertSee(__('uploads.uses.case_photo', locale: $locale));
    }

    #[Test]
    #[DataProvider('locales')]
    public function doctors_add_two_photos_to_an_examination_and_no_file_to_a_lab_result(string $locale): void
    {
        app()->setLocale($locale);
        $this->report([])->assertRedirect();
        $case = HealthCase::query()->withoutGlobalScopes()->firstOrFail();
        $this->enterPanel($this->owner);

        $exam = ['examined_on' => now()->toDateString(), 'severity' => 'low'];
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->callAction('examine', [...$exam, 'photos' => [$this->photo(), $this->photo(), $this->photo()]])->assertHasActionErrors(['photos']);
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->callAction('examine', [...$exam, 'photos' => [$this->photo(), $this->photo()]])->assertHasNoActionErrors();
        $this->assertSame(2, $case->photos()->count());

        $sample = $case->labSamples()->create(['sample_type' => 'leaf', 'collected_on' => now(), 'created_by' => $this->owner->id]);
        Livewire::test(LabSamplesRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewHealthCase::class])
            ->mountAction(TestAction::make('result')->table($sample))
            ->assertFormFieldDoesNotExist('file')
            ->fillForm(['result_on' => now()->toDateString(), 'result' => 'Anthracnose'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Anthracnose', $sample->refresh()->result);
    }

    #[Test]
    public function only_the_platform_admin_sets_crop_pictures(): void
    {
        $this->enterPanel($this->owner);
        Livewire::test(OrgCreateCrop::class)->assertFormFieldExists('code')->assertFormFieldDoesNotExist('image_path');
        tenancy()->end();

        $admin = User::factory()->create(['is_platform_admin' => true]);
        $this->actingAs($admin);
        Filament::setTenant(null, true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail();
        Livewire::test(AdminEditCrop::class, ['record' => $crop->id])
            ->fillForm(['image_path' => UploadedFile::fake()->createWithContent('a.svg', self::SVG)])->call('save');
        $this->assertNull($crop->refresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        Livewire::test(AdminEditCrop::class, ['record' => $crop->id])
            ->fillForm(['image_path' => $this->photo('mango.png')])->call('save')->assertHasNoFormErrors();
        $this->assertStringStartsWith('crops/', (string) $crop->refresh()->image_path);
        Storage::disk('public')->assertExists($crop->image_path);
        $this->assertSame(0, ImageUpload::query()->whereNotNull('repeats_id')->count());

        // The same picture on another crop.
        $other = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'banana')->firstOrFail();
        Livewire::test(AdminEditCrop::class, ['record' => $other->id])
            ->fillForm(['image_path' => $this->photo('mango.png')])->call('save')->assertHasNoFormErrors();
        $this->assertSame(1, ImageUpload::query()->whereNotNull('repeats_id')->count());
    }
}
