<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\Role;
use App\Modules\Organizations\Domain\OrganizationType;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Tenancy\Application\CurrentTenant;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\TenantSecurityTestCase;

final class RoleEditorHttpTest extends TenantSecurityTestCase
{
    public function test_role_permissions_can_be_changed_over_real_livewire_http_requests(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('role-editor-http');
        $role = $this->withinTenant($tenant, $actor, function () use ($tenant, $actor): Role {
            Organization::factory()->create(['type' => OrganizationType::Platform]);
            $member = $this->createMembership($tenant, $actor);
            $this->assignDirectly($tenant, $member, $this->createRole($tenant, 'owner', PermissionKey::cases()));

            return $this->createRole($tenant, 'network-viewer', [PermissionKey::InventoryView]);
        });

        $page = $this->actingAs($actor)->get('/admin/roles/'.$role->getKey().'/edit')->assertOk();
        $html = $page->getContent();
        $this->assertIsString($html);
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshots = array_map(static fn (string $value): string => html_entity_decode($value, ENT_QUOTES), $matches[1]);
        $snapshot = collect($snapshots)->first(static fn (string $value): bool => isset(json_decode($value, true)['data']['record']) && str_contains($value, (string) $role->getKey()));
        $this->assertIsString($snapshot);
        $this->assertFalse(app(CurrentTenant::class)->has());

        Livewire::flushState();
        Filament::setCurrentPanel(null);
        $changed = $this->withHeader('X-Livewire', 'true')->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.module_permissions.inventory' => []],
                'calls' => [],
            ]],
        ])->assertOk();

        app(CurrentTenant::class)->clear();
        Livewire::flushState();
        Filament::setCurrentPanel(null);
        $this->withHeader('X-Livewire', 'true')->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $changed->json('components.0.snapshot'),
                'updates' => [],
                'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
            ]],
        ])->assertOk();

        app(CurrentTenant::class)->clear();
        $this->withinTenant($tenant, $actor, function () use ($role): void {
            $this->assertSame([], $role->permissions()->pluck('permissions.key')->all());
        });
    }
}
