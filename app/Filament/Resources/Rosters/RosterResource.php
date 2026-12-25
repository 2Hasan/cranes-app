<?php

namespace App\Filament\Resources\Rosters;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Services\RosterPeriod;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class RosterResource extends Resource
{
    protected static ?string $model = Roster::class;

    protected static ?string $modelLabel = 'جدول';

    protected static ?string $pluralModelLabel = 'جداول النوبات';

    protected static ?string $navigationLabel = 'جداول النوبات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            // One row for each period: the groups' rosters for it are one roster to the user.
            ->query(Roster::query()
                ->whereIn('id', Roster::query()->selectRaw('min(id)')->groupBy('period_start', 'period_end'))
                ->latest('period_start'))
            ->columns([
                TextColumn::make('period_start')
                    ->label('الفترة')
                    ->formatStateUsing(fn (Roster $record): string => $record->period_start->format('j/n').' – '.$record->period_end->format('j/n/Y'))
                    ->description(fn (Roster $record): string => $record->period_start->locale('ar')->translatedFormat('F Y'))
                    ->weight('semibold'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->state(fn (Roster $record): string => RosterPeriod::statusLabel((new RosterPeriod($record))->status()))
                    ->color(fn (Roster $record): string => RosterPeriod::statusColor((new RosterPeriod($record))->status())),
                TextColumn::make('groups')
                    ->label('المجموعات')
                    ->state(fn (Roster $record): string => (new RosterPeriod($record))->rosters()
                        ->map(fn (Roster $roster): string => $roster->group->letter())
                        ->implode('، '))
                    ->visibleFrom('md'),
                TextColumn::make('people')
                    ->label('عدد الموظفين')
                    ->state(fn (Roster $record): int => RosterEntry::query()
                        ->whereIn('roster_version_id', (new RosterPeriod($record))->versions()->pluck('id'))
                        ->distinct()
                        ->count('employee_id'))
                    ->visibleFrom('md'),
            ])
            ->recordUrl(fn (Roster $record): string => RosterResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('لا توجد جداول بعد')
            ->emptyStateDescription('اضغط «إنشاء جدول» في أعلى الصفحة. يُنشأ جدول واحد لكل المجموعات التي فيها أعضاء.')
            ->emptyStateIcon(Heroicon::OutlinedTableCells);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRosters::route('/'),
            'view' => ViewRoster::route('/{record}'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
