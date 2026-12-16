<?php

namespace App\Filament\Resources\Rosters;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Resources\Rosters\RelationManagers\EntriesRelationManager;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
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
                TextColumn::make('period_start')->label('من')->date('Y-m-d')->weight('semibold'),
                TextColumn::make('period_end')->label('إلى')->date('Y-m-d')->weight('semibold'),
                TextColumn::make('groups')
                    ->label('المجموعات')
                    ->state(fn (Roster $record): string => self::ofPeriod($record)
                        ->map(fn (Roster $roster): string => str_replace('المجموعة ', '', $roster->group->name))
                        ->unique()
                        ->sort()
                        ->implode('، ')),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->state(function (Roster $record): string {
                        $versions = self::latestVersionsOf($record);
                        $approved = $versions->filter->isApproved()->count();

                        return match (true) {
                            $approved === 0 => 'مسودة',
                            $approved === $versions->count() => 'معتمد',
                            default => 'معتمد جزئياً',
                        };
                    }),
                TextColumn::make('people')
                    ->label('عدد الموظفين')
                    ->state(fn (Roster $record): int => RosterEntry::query()
                        ->whereIn('roster_version_id', self::latestVersionsOf($record)->modelKeys())
                        ->distinct()
                        ->count('employee_id')),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('فتح')
                    ->url(fn (Roster $record): string => RosterResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('لا توجد جداول بعد')
            ->emptyStateDescription('اضغط «إنشاء جدول مسودة» في أعلى الصفحة. يحتاج ذلك إلى مجموعات فيها أعضاء.')
            ->emptyStateIcon(Heroicon::OutlinedTableCells);
    }

    /** @return Collection<int, Roster> */
    private static function ofPeriod(Roster $record): Collection
    {
        return $record->samePeriod()->with(['group', 'versions'])->get();
    }

    /** @return EloquentCollection<int, RosterVersion> The newest version of each group's roster in the period. */
    private static function latestVersionsOf(Roster $record): EloquentCollection
    {
        return new EloquentCollection(self::ofPeriod($record)
            ->map(fn (Roster $roster): ?RosterVersion => $roster->versions->sortBy('version_no')->last())
            ->filter()
            ->values()
            ->all());
    }

    public static function getRelations(): array
    {
        return [
            EntriesRelationManager::class,
        ];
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
