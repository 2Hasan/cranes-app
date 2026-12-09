<?php

namespace App\Filament\Resources\Rosters;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Resources\Rosters\RelationManagers\EntriesRelationManager;
use App\Models\Roster;
use BackedEnum;
use Filament\Actions\Action;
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
            ->query(Roster::query()->with(['group', 'versions'])->withCount('entries')->latest('period_start'))
            ->columns([
                TextColumn::make('group.name')->label('المجموعة')->weight('semibold'),
                TextColumn::make('period_start')->label('من')->date('Y-m-d'),
                TextColumn::make('period_end')->label('إلى')->date('Y-m-d'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->state(fn (Roster $record): string => $record->latestVersion()?->status ?? 'draft')
                    ->formatStateUsing(fn (string $state): string => $state === 'approved' ? 'معتمد' : 'مسودة'),
                TextColumn::make('entries_count')->label('عدد الإدخالات')->numeric(),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('فتح')
                    ->url(fn (Roster $record): string => RosterResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('لا توجد جداول بعد')
            ->emptyStateDescription('اضغط «إنشاء جدول مسودة» في أعلى الصفحة. يحتاج ذلك إلى مجموعة لها نمط دوام.')
            ->emptyStateIcon(Heroicon::OutlinedTableCells);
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
