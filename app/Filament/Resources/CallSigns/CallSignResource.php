<?php

namespace App\Filament\Resources\CallSigns;

use App\Enums\AdminNavigation;
use App\Filament\Resources\CallSigns\Pages\ManageCallSigns;
use App\Models\CallSign;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class CallSignResource extends Resource
{
    protected static ?string $model = CallSign::class;

    protected static ?string $modelLabel = 'نداء';

    protected static ?string $pluralModelLabel = 'أسماء النداء';

    protected static ?string $navigationLabel = 'أسماء النداء';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::People;

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->label('اسم النداء')
                ->required()
                ->maxLength(20)
                ->unique(table: CallSign::class, column: 'code', ignoreRecord: true),
            TextInput::make('vehicle')
                ->label('الآلية')
                ->placeholder('سطحة ( 1 )')
                ->maxLength(60)
                ->helperText('تظهر مع الشارع في كشف الواجبات لمن عليه هذا النداء.'),
            TextInput::make('street')
                ->label('الشارع ومكان التوقف')
                ->maxLength(200),
            TextInput::make('sort_order')
                ->label('الترتيب')
                ->numeric()
                ->default(0),
            Toggle::make('is_fixed')
                ->label('ثابت في كل نوبة')
                ->helperText('النداءات الثابتة تُعطى أولاً لموظفي كل نوبة، ويتناوبون عليها مع الدورة. ما عداها إضافي، يأخذه الموظف الزائد عن عددها. للجدول الموجود اختر من صفحته «المزيد» ثم «توزيع النداءات من جديد».'),
            Toggle::make('is_active')
                ->label('مفعّل')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('code')->label('النداء')->weight('semibold'),
                TextColumn::make('vehicle')->label('الآلية')->placeholder('—'),
                TextColumn::make('street')->label('الشارع ومكان التوقف')->placeholder('—')->wrap(),
                TextColumn::make('sort_order')->label('الترتيب')->numeric(),
                TextColumn::make('is_fixed')
                    ->label('النوع')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'ثابت في كل نوبة' : 'إضافي')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                IconColumn::make('is_active')->label('مفعّل')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->label('تعديل'),
            ])
            ->emptyStateHeading('لا توجد أسماء نداء')
            ->emptyStateDescription('أضف أسماء النداء اللاسلكي. تُوزَّع على الموظفين حسب تسلسل كل مجموعة.')
            ->emptyStateIcon(Heroicon::OutlinedMegaphone);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCallSigns::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('callsigns.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('callsigns.manage') ?? false;
    }
}
