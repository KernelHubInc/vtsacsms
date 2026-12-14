<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Filament\Operator\Resources\Memberships\Pages\ListMemberships;
use App\Filament\Platform\Pages\OnboardOperator;
use App\Models\User;
use App\Modules\Locations\Domain\Models\Site;
use App\Modules\Organizations\Application\AuthorizationService;
use App\Modules\Organizations\Application\OperatorOnboarding;
use App\Modules\Organizations\Application\WorkforceRolePresets;
use App\Modules\Organizations\Domain\Models\Membership;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\Role;
use App\Modules\Organizations\Domain\OrganizationType;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Organizations\Domain\ResourceScope;
use App\Modules\Organizations\Domain\ScopeType;
use App\Modules\Organizations\Domain\WorkforceRolePreset;
use App\Modules\Tenancy\Domain\Models\Tenant;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TenantSecurityTestCase;

final class UserAccessActionsTest extends TenantSecurityTestCase
{
    private Tenant $tenant;

    private User $actor;

    private Membership $member;

    private Organization $operator;

    private Role $role;

    private Role $restrictedRole;

    /** @return array<string, array{string, string}> */
    public static function portals(): array
    {
        return [
            'staging admin' => ['staging', 'admin'],
            'staging operator' => ['staging', 'operator'],
            'production admin' => ['production', 'admin'],
            'production operator' => ['production', 'operator'],
        ];
    }

    #[DataProvider('portals')]
    public function test_invitation_and_assignment_use_the_selected_operator(string $environment, string $panel): void
    {
        $this->prepareAccess($environment, $panel);
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            $data = ['coverage' => 'organization:'.$this->operator->getKey(), 'role_id' => $this->role->getKey()];
            Livewire::test(ListMemberships::class)->mountAction('inviteUser')
                ->set('mountedActions.0.data.email', 'new-staff@example.test')
                ->set('mountedActions.0.data.coverage', $data['coverage'])
                ->set('mountedActions.0.data.role_id', $data['role_id'])
                ->callMountedAction()->assertHasNoActionErrors();
            $this->assertDatabaseHas('user_invitations', [
                'email' => 'new-staff@example.test', 'tenant_id' => $this->tenant->getKey(),
                'organization_id' => $this->operator->getKey(), 'scope_type' => 'organization',
                'scope_id' => $this->operator->getKey(), 'role_id' => $this->role->getKey(),
            ]);
            for ($attempt = 0; $attempt < 2; $attempt++) {
                Livewire::test(ListMemberships::class)->mountAction('assignRole')
                    ->set('mountedActions.0.data.membership_id', $this->member->getKey())
                    ->set('mountedActions.0.data.coverage', $data['coverage'])
                    ->set('mountedActions.0.data.role_id', $data['role_id'])
                    ->callMountedAction()->assertHasNoActionErrors();
            }
            self::assertSame(1, $this->member->assignments()->count());
            $this->assertDatabaseHas('role_assignments', [
                'membership_id' => $this->member->getKey(), 'scope_type' => 'organization',
                'scope_id' => $this->operator->getKey(), 'role_id' => $this->role->getKey(),
            ]);
        });
    }

    #[DataProvider('portals')]
    public function test_unheld_role_permissions_show_validation_without_creating_access(string $environment, string $panel): void
    {
        $this->prepareAccess($environment, $panel);
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            foreach (['inviteUser', 'assignRole'] as $action) {
                $component = Livewire::test(ListMemberships::class)->mountAction($action);
                $component->set('mountedActions.0.data.'.($action === 'inviteUser' ? 'email' : 'membership_id'),
                    $action === 'inviteUser' ? 'new-staff@example.test' : $this->member->getKey())
                    ->set('mountedActions.0.data.coverage', 'organization:'.$this->operator->getKey())
                    ->set('mountedActions.0.data.role_id', $this->restrictedRole->getKey())
                    ->callMountedAction()->assertHasActionErrors(['role_id']);
            }
            self::assertSame(0, $this->member->assignments()->count());
            $this->assertDatabaseCount('user_invitations', 0);
            Notification::assertNothingSent();
        });
    }

    public function test_operator_cannot_submit_tenant_or_another_operator_scope(): void
    {
        $this->prepareAccess('production', 'operator');
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            $outside = Organization::factory()->create(['type' => OrganizationType::ChargePointOperator, 'is_active' => true]);
            foreach (['tenant', 'organization:'.$outside->getKey()] as $coverage) {
                Livewire::test(ListMemberships::class)->mountAction('inviteUser')
                    ->set('mountedActions.0.data.email', 'new-staff@example.test')
                    ->set('mountedActions.0.data.coverage', $coverage)
                    ->set('mountedActions.0.data.role_id', $this->role->getKey())
                    ->callMountedAction()->assertHasActionErrors(['coverage']);
            }
            $this->assertDatabaseCount('user_invitations', 0);
            Notification::assertNothingSent();
        });
    }

    public function test_production_administrator_retains_operator_onboarding(): void
    {
        $this->prepareAccess('production', 'admin');
        app(WorkforceRolePresets::class)->sync();
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            self::assertTrue(OnboardOperator::canAccess());
            Livewire::test(OnboardOperator::class)->assertOk()->assertSee('Onboard an operator');
            self::assertTrue(collect(Filament::getNavigation())->contains(
                fn ($group): bool => collect($group->getItems())->map->getLabel()->contains('Onboard operator'),
            ));
            $role = Role::query()->where('key', WorkforceRolePreset::OperatorAccessAdministrator->value)->sole();
            self::assertArrayHasKey((string) $role->getKey(), app(OperatorOnboarding::class)->roles($this->actor));
            self::assertArrayNotHasKey((string) $this->restrictedRole->getKey(), app(OperatorOnboarding::class)->roles($this->actor));
            self::assertFalse(app(AuthorizationService::class)->allows($this->actor, PermissionKey::BillingView));
            Livewire::test(ListMemberships::class)->mountAction('inviteUser')
                ->set('mountedActions.0.data.email', 'operator-access@example.test')
                ->set('mountedActions.0.data.coverage', 'organization:'.$this->operator->getKey())
                ->set('mountedActions.0.data.role_id', $role->getKey())
                ->callMountedAction()->assertHasNoActionErrors();
            $this->assertDatabaseHas('user_invitations', ['email' => 'operator-access@example.test', 'role_id' => $role->getKey()]);
        });
    }

    public function test_operator_cannot_assign_a_membership_outside_its_organization(): void
    {
        $this->prepareAccess('production', 'operator');
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            $outside = Organization::factory()->create(['type' => OrganizationType::ChargePointOperator, 'is_active' => true]);
            $member = $this->createMembership($this->tenant, $this->createUser());
            $member->update(['organization_id' => $outside->getKey()]);
            Livewire::test(ListMemberships::class)->mountAction('assignRole')
                ->set('mountedActions.0.data.membership_id', $member->getKey())
                ->set('mountedActions.0.data.coverage', 'organization:'.$this->operator->getKey())
                ->set('mountedActions.0.data.role_id', $this->role->getKey())
                ->callMountedAction()->assertHasActionErrors(['membership_id']);
            self::assertSame(0, $member->assignments()->count());
        });
    }

    public function test_onboarding_explains_an_operator_only_role_at_site_scope(): void
    {
        $this->prepareAccess('production', 'admin');
        app(WorkforceRolePresets::class)->sync();
        $this->withinTenant($this->tenant, $this->actor, function (): void {
            $site = Site::factory()->activePublic()->create(['operator_organization_id' => $this->operator->getKey()]);
            $role = Role::query()->where('key', WorkforceRolePreset::OperatorAccessAdministrator->value)->sole();
            Livewire::test(OnboardOperator::class)
                ->set('mode', 'existing')->set('organization_id', $this->operator->getKey())
                ->set('email', 'site-onboarding@example.test')->set('role_id', $role->getKey())
                ->set('scope', 'site')->set('site_id', $site->getKey())
                ->call('finish')->assertHasErrors(['role_id'])->assertSet('step', 2)
                ->assertSet('completedOrganization', null);
            $this->assertDatabaseCount('user_invitations', 0);
            Notification::assertNothingSent();
        });
    }

    public function test_foreign_tenant_roles_are_rejected_by_the_form(): void
    {
        $this->prepareAccess('production', 'admin');
        $other = $this->createTenant('foreign-access-actions');
        $role = $this->withinTenant($other, $this->actor, fn () => $this->createRole($other, 'foreign-role', [PermissionKey::OperatorPanelAccess]));
        $this->withinTenant($this->tenant, $this->actor, function () use ($role): void {
            Livewire::test(ListMemberships::class)->mountAction('inviteUser')
                ->set('mountedActions.0.data.email', 'foreign-role@example.test')
                ->set('mountedActions.0.data.coverage', 'organization:'.$this->operator->getKey())
                ->set('mountedActions.0.data.role_id', $role->getKey())
                ->callMountedAction()->assertHasActionErrors(['role_id']);
            $this->assertDatabaseCount('user_invitations', 0);
            Notification::assertNothingSent();
        });
    }

    private function prepareAccess(string $environment, string $panel): void
    {
        Notification::fake();
        $this->app->instance('env', $environment);
        $this->tenant = $this->createTenant('access-actions');
        $this->actor = $this->createUser();
        $this->actingAs($this->actor);
        Filament::setCurrentPanel(Filament::getPanel($panel));
        $this->withinTenant($this->tenant, $this->actor, function () use ($panel): void {
            Organization::factory()->create(['type' => OrganizationType::Platform, 'is_active' => true]);
            $this->operator = Organization::factory()->create(['type' => OrganizationType::ChargePointOperator, 'is_active' => true]);
            $this->role = $this->createRole($this->tenant, 'operator-access', [
                PermissionKey::OperatorPanelAccess, PermissionKey::MembershipView, PermissionKey::InvitationManage,
                PermissionKey::RoleAssign, PermissionKey::LocationView, PermissionKey::ChargingSessionView,
            ]);
            $this->restrictedRole = $this->createRole($this->tenant, 'operator-finance', [
                PermissionKey::OperatorPanelAccess, PermissionKey::BillingView, PermissionKey::ChargingSessionReview,
            ]);
            $permissions = WorkforceRolePreset::OperatorAccessAdministrator->permissions();
            if ($panel === 'admin') {
                $permissions = [...$permissions, PermissionKey::PlatformPanelAccess, PermissionKey::OrganizationManage, PermissionKey::OrganizationView];
            }
            $actorRole = $this->createRole($this->tenant, 'production-administrator', $permissions);
            $this->assignDirectly($this->tenant, $this->createMembership($this->tenant, $this->actor), $actorRole,
                $panel === 'admin' ? ResourceScope::tenant() : new ResourceScope(ScopeType::Organization, (string) $this->operator->getKey()));
            $this->member = $this->createMembership($this->tenant, $this->createUser());
            $this->member->update(['organization_id' => $this->operator->getKey()]);
        });
    }
}
