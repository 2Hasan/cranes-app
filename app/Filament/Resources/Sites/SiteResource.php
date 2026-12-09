<?php

namespace App\Filament\Resources\Sites;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Sites\Pages\ManageSites;
use App\Models\Site;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SiteResource extends Resource
{
    protected static ?string $model = Site::class;

    protected static ?string $modelLabel = 'موقع';

    protected static ?string $pluralModelLabel = 'المواقع';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Equipment;

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('اسم الموقع')
                ->required()
                ->unique(ignoreRecord: true),
            Textarea::make('details')
                ->label('تفاصيل الموقع')
                ->maxLength(1000)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('الموقع')
                    ->searchable(),
                TextColumn::make('cranes_count')
                    ->label('عدد الرافعات')
                    ->counts('cranes'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSites::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('sites.manage') ?? false;
    }
}
