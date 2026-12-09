<?php

namespace App\Filament\Resources\ShiftTypes;

use App\Enums\AdminNavigation;
use App\Filament\Resources\ShiftTypes\Pages\ManageShiftTypes;
use App\Models\ShiftType;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class ShiftTypeResource extends Resource
{
    protected static ?string $model = ShiftType::class;

    protected static ?string $modelLabel = 'نوع نوبة';

    protected static ?string $pluralModelLabel = 'أنواع النوبات';

    protected static ?string $navigationLabel = 'أنواع النوبات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('الاسم')
                ->required()
                ->maxLength(60),
            TextInput::make('code')
                ->label('الرمز الداخلي')
                ->required()
                ->alphaDash()
                ->maxLength(40)
                ->unique(table: ShiftType::class, column: 'code', ignoreRecord: true)
                ->helperText('يُستخدم في قواعد الراحة. لا يتغير بعد إنشاء النوبة.'),
            TextInput::make('starts_at')
                ->label('وقت البداية')
                ->type('time')
                ->required(),
            TextInput::make('ends_at')
                ->label('وقت النهاية')
                ->type('time')
                ->required()
                ->helperText('إذا كان وقت النهاية قبل البداية، تعبر النوبة منتصف الليل.'),
            Select::make('color')
                ->label('اللون')
                ->options([
                    'amber' => 'كهرماني',
                    'indigo' => 'نيلي',
                    'slate' => 'رمادي',
                    'teal' => 'فيروزي',
                ])
                ->default('teal')
                ->required(),
            Toggle::make('is_active')
                ->label('مفعّلة')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at')
            ->columns([
                TextColumn::make('name')->label('الاسم')->weight('semibold'),
                TextColumn::make('code')->label('الرمز')->color('gray'),
                TextColumn::make('starts_at')->label('البداية'),
                TextColumn::make('ends_at')->label('النهاية'),
            ])
            ->recordActions([
                EditAction::make()->label('تعديل'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageShiftTypes::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('patterns.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('patterns.manage') ?? false;
    }
}
