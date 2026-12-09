<?php

namespace App\Filament\Resources\Tires;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Tires\Pages\ListTireTransfers;
use App\Filament\Resources\Tires\Tables\TireTransfersTable;
use App\Models\TireTransfer;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class TireTransferResource extends Resource
{
    protected static ?string $model = TireTransfer::class;

    protected static ?string $modelLabel = 'نقل مطاط';

    protected static ?string $pluralModelLabel = 'المطاط';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Equipment;

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return TireTransfersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTireTransfers::route('/'),
        ];
    }

    /**
     * Opening the tire page needs at least one tire permission; each button checks its own.
     *
     * @var list<string>
     */
    public const PERMISSIONS = [
        'tires.intake', 'tires.transfer', 'tires.damage', 'tires.owner_return',
        'tires.return', 'tires.report', 'tires.logs',
    ];

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyPermission(self::PERMISSIONS) ?? false;
    }
}
