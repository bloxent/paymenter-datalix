<?php

namespace Paymenter\Extensions\Servers\Datalix\Admin\Resources;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Paymenter\Extensions\Servers\Datalix\Keeper;
use Paymenter\Extensions\Servers\Datalix\Models\Machine;
use Paymenter\Extensions\Servers\Datalix\Refused;
use Paymenter\Extensions\Servers\Datalix\Unsure;

/** What is rented at Datalix, until when it is paid there, and what needs a person. */
class MachineResource extends Resource
{
    protected static ?string $model = Machine::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-server-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Extensions';

    protected static ?string $navigationLabel = 'Datalix';

    protected static ?string $modelLabel = 'Datalix server';

    protected static ?string $slug = 'datalix';

    private const array STATES = [Machine::ORDERING => 'Being ordered', Machine::RUNNING => 'Rented', Machine::STUCK => 'Needs you', Machine::ENDED => 'Not paid any longer', Machine::GONE => 'Deleted at Datalix'];

    private const array NOTES = ['silence' => 'Datalix did not answer. Look at the order in your Datalix account.', 'creditlimitreached' => 'The credit at Datalix is not enough. It goes on by itself once there is credit.', 'packetsoldout' => 'Sold out at Datalix. It goes on by itself once there is stock.',
        'gone' => 'Datalix has no such server any longer.', 'orderExternalIdNoService' => 'Datalix knows the order but made no server. Ask their support.', 'invaliddnsrecord' => 'The domain does not point to Datalix yet.'];

    public static function getNavigationBadge(): ?string
    {
        return ((string) Machine::where('state', Machine::STUCK)->count()) ?: null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['service.user', 'service.product']))
            ->columns([
                TextColumn::make('service_id')->label('Service')->formatStateUsing(fn (Machine $record) => $record->service ? "#{$record->service_id} {$record->service->product?->name}" : "#{$record->service_id} (deleted)")
                    ->url(fn (Machine $record) => $record->service ? route('filament.admin.resources.services.edit', $record->service_id) : null)->searchable(),
                TextColumn::make('service.user.email')->label('Customer')->placeholder('-'),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state) => self::STATES[$state] ?? $state)->color(fn (string $state) => $state === Machine::STUCK ? 'danger' : null)
                    ->description(fn (Machine $record) => $record->note ? (self::NOTES[$record->note] ?? "Datalix: {$record->note}") : null)->wrap(),
                TextColumn::make('seen_until')->label('Paid at Datalix until')->date()->sortable()->placeholder('-'),
                TextColumn::make('service.expires_at')->label('Paid in the shop until')->date()->placeholder('-'),
                TextColumn::make('datalix_id')->label('Id at Datalix')->copyable()->searchable()->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('external_id')->label('Name of the order')->copyable()->searchable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([SelectFilter::make('state')->options(self::STATES)])
            ->recordActions([
                Action::make('again')->label('Try again')->authorize('update')
                    ->visible(fn (Machine $record) => $record->state === Machine::STUCK || $record->state === Machine::ORDERING)
                    ->requiresConfirmation()->modalDescription('An order is sent under the same name, so Datalix never makes a second server. A renewal looks at the end date first.')
                    ->action(fn (Machine $record) => self::again($record)),
                Action::make('look')->label('Compare now')->authorize('update')->visible(fn (Machine $record) => $record->state === Machine::RUNNING)
                    ->action(function (Machine $record): void {
                        Keeper::keep($record);
                        self::say($record->refresh()->note ? 'Datalix said no. The reason stands in the list.' : 'Both sides agree.', ! $record->note);
                    }),
            ]);
    }

    private static function again(Machine $record): void
    {
        if ($record->datalix_id) {
            $record->update(['state' => Machine::RUNNING, 'tries' => 0, 'note' => null]);
            Keeper::keep($record);
            self::say($record->refresh()->note ? 'Datalix said no. The reason stands in the list.' : 'Done.', ! $record->note);

            return;
        }
        $record->update(['tries' => 0]);
        try {
            Keeper::place($record);
            self::say('Datalix made the server.', true);
        } catch (Refused|Unsure $e) {
            self::say($e->getMessage(), false);
        }
    }

    private static function say(string $text, bool $good): void
    {
        $note = Notification::make()->title($text);
        ($good ? $note->success() : $note->danger())->send();
    }

    public static function getPages(): array
    {
        return ['index' => MachineResource\Pages\ListMachines::route('/')];
    }
}
