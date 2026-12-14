<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Role;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Middleware\InitializeTenancyFromFilament;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PanelTenantMiddlewareTest extends TestCase
{
    /**
     * Livewire re-runs panel middleware for a component update and runs the component
     * after the pipeline returns (form submits, actions, lazy tables). The organization
     * must still be set then, and be cleared only when the request ends.
     */
    #[Test]
    public function the_organization_stays_set_until_the_request_ends(): void
    {
        $organization = Organization::factory()->create();
        $this->actingAs($this->memberOf($organization, Role::OrgOwner));
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($organization);
        $middleware = new InitializeTenancyFromFilament;

        $request = Request::create('/livewire/update', 'POST');
        $response = $middleware->handle($request, fn () => new Response('ok'));

        $this->assertTrue(tenancy()->initialized);
        $this->assertSame($organization->id, tenant()->getTenantKey());

        $middleware->terminate($request, $response);
        $this->assertFalse(tenancy()->initialized);
    }
}
