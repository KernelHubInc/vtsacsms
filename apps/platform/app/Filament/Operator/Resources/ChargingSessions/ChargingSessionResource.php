<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\ChargingSessions;

use App\Filament\Operator\Resources\ChargingSessions\Pages\ListChargingSessions;
use App\Filament\Shared\Actions\RecordViewAction;
use App\Models\User;
use App\Modules\Charging\Application\AccessibleChargingSessionsQuery;
use App\Modules\Charging\Application\PendingStartRecovery;
use App\Modules\Charging\Application\RemoteStopService;
use App\Modules\Charging\Domain\ChargingSessionState;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Organizations\Application\AuthorizationService;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Organizations\Domain\ResourceScope;
use App\Modules\Organizations\Domain\ScopeType;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

final class ChargingSessionResource extends Resource
{
    protected static ?string $model = ChargingSession::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Charging network';

    protected static ?string $navigationLabel = 'Session diagnostics';

    public static function table(Table $table): Table
    {
        return $table
            ->poll('2s')
            ->columns([
                TextColumn::make('id')->label('Session')->copyable()->searchable(),
                TextColumn::make('state')->badge()->sortable(),
                TextColumn::make('charge_point_identity')->label('Charger')->searchable(),
                TextColumn::make('protocol_transaction_id')->label('Transaction')->placeholder('Awaiting evidence'),
                TextColumn::make('energy_wh')->label('Energy (Wh)')->numeric()->sortable(),
                TextColumn::make('estimated_cost_minor')->label('Estimated minor')->numeric()->placeholder('—')
                    ->visible(fn (): bool => ! app()->environment('staging') || self::canSeeFinanceAnywhere())
                    ->state(fn (ChargingSession $record): ?int => self::canSeeFinance($record) ? $record->estimated_cost_minor : null),
                TextColumn::make('currency')->placeholder('Unrated'),
                TextColumn::make('anomaly_flags')->label('Anomalies')->formatStateUsing(
                    fn (mixed $state): string => is_array($state) && $state !== [] ? implode(', ', $state) : 'None',
                )->wrap(),
                TextColumn::make('requested_at')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->options(collect(ChargingSessionState::cases())->mapWithKeys(
                        fn (ChargingSessionState $state): array => [
                            $state->value => str($state->value)->headline()->toString(),
                        ],
                    )->all()),
            ])
            ->recordActions([
                RecordViewAction::make([
                    'id' => 'Session',
                    'state' => 'State',
                    'site.name' => 'Site',
                    'charge_point_identity' => 'Charger',
                    'protocol_transaction_id' => 'Protocol transaction',
                    'energy_wh' => 'Energy (Wh)',
                    'estimated_cost_minor' => 'Estimated cost (minor units)',
                    'final_cost_minor' => 'Final cost (minor units)',
                    'currency' => 'Currency',
                    'requested_at' => 'Requested at (UTC)',
                    'started_at' => 'Started at (UTC)',
                    'ended_at' => 'Ended at (UTC)',
                ], static fn (string $field, Model $record): bool => ! in_array($field, ['estimated_cost_minor', 'final_cost_minor'], true)
                    || ($record instanceof ChargingSession && self::canSeeFinance($record))),
                Action::make('remoteStop')
                    ->label('Remote stop')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ChargingSession $record): bool => self::canRemoteStop($record))
                    ->action(function (ChargingSession $record): void {
                        abort_unless(self::canRemoteStop($record), 403);
                        app(RemoteStopService::class)->request($record, 'portal:'.Str::ulid());
                        Notification::make()
                            ->title('Remote stop requested')
                            ->body('The session remains in stopping state until charger evidence is received.')
                            ->success()
                            ->send();
                    }),
                self::recoveryAction(false),
                self::recoveryAction(true),
            ])
            ->defaultSort('requested_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListChargingSessions::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();
        $query = parent::getEloquentQuery()->with(['commands' => fn ($q) => $q
            ->whereIn('type', ['recover_pending_start', 'restore_recovery_connector'])->with('recoveryTransitions')]);

        return $user instanceof User
            ? $query->whereIn('charging_sessions.id', app(AccessibleChargingSessionsQuery::class)->for($user)->select('charging_sessions.id'))
            : $query->whereRaw('1 = 0');
    }

    private static function recoveryAction(bool $restore): Action
    {
        return Action::make($restore ? 'restoreRecoveryConnector' : 'recoverPendingStart')
            ->label($restore ? 'Return connector to service' : 'Recover unconfirmed start')
            ->color($restore ? 'warning' : 'danger')
            ->requiresConfirmation()
            ->modalHeading($restore ? 'Return this connector to service?' : 'Isolate this connector to recover the start?')
            ->modalContent(fn (ChargingSession $record) => view('filament.charging.pending-start-recovery', [
                'details' => app(PendingStartRecovery::class)->inspect($record), 'restore' => $restore,
            ]))
            ->schema([
                Textarea::make('reason')->label('Recovery reason')->required()->minLength(10)->maxLength(500),
                Checkbox::make('confirmed')->label($restore
                    ? 'I confirm this connector may return to service. This does not start charging.'
                    : 'I confirm this connector may be taken out of service. Funds remain held until safe cancellation is confirmed.')
                    ->accepted()->required(),
                Checkbox::make('disconnected_confirmed')->label('I have confirmed the EV is disconnected and no power is flowing.')
                    ->accepted()->required()->visible($restore)->dehydrated($restore),
            ])
            ->visible(function (ChargingSession $record) use ($restore): bool {
                $user = auth()->user();
                if (! config('features.pending_start_recovery') || ! $user instanceof User
                    || ! app(PendingStartRecovery::class)->canOperate($user, $record) || $record->protocol !== 'ocpp1.6') {
                    return false;
                }
                $isolation = $record->commands->first(fn (ChargerCommand $command): bool => $command->type->value === 'recover_pending_start');
                if ($restore) {
                    return $isolation !== null && $isolation->dispatched_at !== null && $isolation->state->isTerminal()
                        && in_array($record->state->value, ['completed', 'cancelled', 'failed', 'expired'], true)
                        && $isolation->state->value !== 'rejected' && ! $isolation->recoveryTransitions->contains('to_state', 'restored');
                }

                return $isolation === null && $record->started_at === null && $record->protocol_transaction_id === null
                    && $record->energy_wh === 0 && in_array($record->state->value, ['requested', 'authorizing', 'authorized', 'starting'], true);
            })
            ->action(function (ChargingSession $record, array $data) use ($restore): void {
                $user = auth()->user();
                abort_unless($user instanceof User, 403);
                app(PendingStartRecovery::class)->request($user, $record, $data, $restore);
                Notification::make()->title('Recovery status check requested')
                    ->body('Wait for fresh charger confirmation. Review Command diagnostics for Accepted, Scheduled, rejected or timed-out results.')
                    ->success()->send();
            });
    }

    private static function canRemoteStop(ChargingSession $session): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $session->protocol_transaction_id !== null
            && in_array($session->state, [
                ChargingSessionState::Starting,
                ChargingSessionState::Charging,
                ChargingSessionState::SuspendedByEv,
                ChargingSessionState::SuspendedByEvse,
            ], true)
            && app(AuthorizationService::class)->allows(
                $user,
                PermissionKey::ChargingRemoteCommand,
                new ResourceScope(ScopeType::Site, $session->site_id),
            );
    }

    private static function canSeeFinanceAnywhere(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(AuthorizationService::class)->holdsAnywhere($user, PermissionKey::PaymentView);
    }

    private static function canSeeFinance(ChargingSession $session): bool
    {
        if (! app()->environment('staging')) {
            return true;
        }
        $user = auth()->user();

        return $user instanceof User && app(AuthorizationService::class)->allows(
            $user, PermissionKey::PaymentView, new ResourceScope(ScopeType::Site, $session->site_id),
        );
    }
}
