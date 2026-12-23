<?php

namespace Tests\Feature\Panels;

use App\Domains\Access\Enums\Role;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The platform admin's Users page: blocking people and giving admin access. */
class UserAdminTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->admin = User::factory()->platformAdmin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function the_admin_can_block_someone_and_let_them_back(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['is_active' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($user->refresh()->is_active);

        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['is_active' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($user->refresh()->is_active);
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_blocked_person_is_signed_out_at_their_next_click(string $locale): void
    {
        $user = User::factory()->create(['locale' => $locale]);
        $this->actingAs($user)->get('/dashboard')->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/login')->assertOk();
    }

    #[Test]
    public function the_admin_can_make_and_unmake_another_admin(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Second admin', 'email' => 'second@example.test', 'locale' => 'ar', 'password' => 'long-enough', 'is_active' => true, 'is_platform_admin' => true])
            ->call('create')->assertHasNoFormErrors();
        $second = User::query()->where('email', 'second@example.test')->firstOrFail();
        $this->assertTrue($second->is_platform_admin);
        $this->assertTrue($second->is_active);

        Livewire::test(EditUser::class, ['record' => $second->id])->fillForm(['is_platform_admin' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($second->refresh()->is_platform_admin);
    }

    #[Test]
    public function admins_can_change_their_own_name_but_not_lock_themselves_out(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $this->admin->id])
            ->assertFormFieldIsDisabled('is_active')->assertFormFieldIsDisabled('is_platform_admin')
            ->fillForm(['name' => 'New name'])->set('data.is_active', false)->set('data.is_platform_admin', false)
            ->call('save')->assertHasNoFormErrors();
        $this->admin->refresh();
        $this->assertSame('New name', $this->admin->name);
        $this->assertTrue($this->admin->is_active);
        $this->assertTrue($this->admin->is_platform_admin);
    }

    /** Opening a record and saving it unchanged must work on every edit page of the platform panel. */
    #[Test]
    public function every_edit_page_saves_unchanged(): void
    {
        $this->actingAs($this->admin);
        $saved = 0;
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $page = $resource::getPages()['edit'] ?? null;
            $record = $page ? $resource::getEloquentQuery()->first() : null;
            if ($record === null) {
                continue;
            }
            Livewire::test($page->getPage(), ['record' => $record->getKey()])->call('save')->assertHasNoFormErrors();
            $saved++;
        }
        $this->assertGreaterThan(8, $saved);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_equipment_types_list_opens_with_the_organizations_own_type(string $locale): void
    {
        $organization = Organization::factory()->create(['default_locale' => $locale]);
        $owner = $this->memberOf($organization, Role::OrgOwner, ['locale' => $locale]);
        tenancy()->initialize($organization);
        EquipmentType::query()->create(['name' => ['ar' => 'عربة', 'en' => 'Cart']]);

        $this->actingAs($owner)->get("/org/{$organization->slug}/equipment-types")
            ->assertOk()->assertSee(trans('fields.catalogue_source_own', [], $locale));
    }
}
