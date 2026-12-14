<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\Memberships\Pages;

use App\Filament\Operator\Resources\Memberships\MembershipResource;
use App\Filament\Operator\Resources\Memberships\WorkforceAccessForm;
use App\Models\User;
use App\Modules\Identity\Application\InvitationService;
use App\Modules\Organizations\Application\AuthorizationService;
use App\Modules\Organizations\Domain\Models\Membership;
use App\Modules\Organizations\Domain\PermissionKey;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

final class ListMemberships extends ListRecords
{
    protected static string $resource = MembershipResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inviteUser')
                ->label('Invite user')
                ->visible(fn (): bool => app(AuthorizationService::class)->holdsAnywhere(
                    $this->actor(),
                    PermissionKey::InvitationManage,
                ))
                ->schema([
                    TextInput::make('email')->email()->required()->maxLength(254),
                    ...app(WorkforceAccessForm::class)->fields($this->actor(), PermissionKey::InvitationManage),
                ])
                ->action(function (array $data): void {
                    $actor = $this->actor();
                    $access = app(WorkforceAccessForm::class);
                    [$scope, $role] = $access->selection($actor, $data, PermissionKey::InvitationManage);
                    $organization = $access->organization($scope);
                    app(InvitationService::class)->invite(
                        $actor,
                        $this->stringValue($data, 'email'),
                        $organization,
                        $role,
                        $scope,
                    );
                    Notification::make()->title('Invitation queued')->body('The recipient will receive a link to accept access.')->success()->send();
                }),
            Action::make('assignRole')
                ->label('Assign role')
                ->visible(fn (): bool => app(AuthorizationService::class)->holdsAnywhere(
                    $this->actor(),
                    PermissionKey::RoleAssign,
                ))
                ->schema([
                    Select::make('membership_id')->label('User membership')
                        ->options(fn (): array => MembershipResource::getEloquentQuery()->get()
                            ->mapWithKeys(fn (Membership $member): array => [
                                (string) $member->getKey() => $member->user->name.' · '.$member->user->email,
                            ])->all())
                        ->searchable()->required(),
                    ...app(WorkforceAccessForm::class)->fields($this->actor(), PermissionKey::RoleAssign),
                ])
                ->action(function (array $data): void {
                    $actor = $this->actor();
                    $member = MembershipResource::getEloquentQuery()->findOrFail($this->stringValue($data, 'membership_id'));
                    [$scope, $role] = app(WorkforceAccessForm::class)->selection($actor, $data, PermissionKey::RoleAssign, $member);
                    $added = MembershipResource::addAccess($actor, $member, $role, $scope);
                    Notification::make()->title($added ? 'Role assigned' : 'This access is already active')->success()->send();
                }),
        ];
    }

    /** @param array<string, mixed> $data */
    private function stringValue(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \InvalidArgumentException("{$key} is required.");
        }

        return $value;
    }

    private function actor(): User
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            throw new \LogicException('A panel actor is required.');
        }

        return $user;
    }
}
