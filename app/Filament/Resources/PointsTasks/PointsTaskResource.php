<?php

namespace App\Filament\Resources\PointsTasks;

use App\Enums\AdminNavigation;
use App\Filament\Resources\PointsTasks\Pages\ManagePointsTasks;
use App\Models\PointsTask;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PointsTaskResource extends Resource
{
    protected static ?string $model = PointsTask::class;

    protected static ?string $modelLabel = 'مهمة نقاط';

    protected static ?string $pluralModelLabel = 'مهام النقاط';

    protected static ?string $navigationLabel = 'مهام النقاط';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('اسم المهمة')->required()->maxLength(120),
            Textarea::make('description')->label('الوصف')->maxLength(1000),
            TextInput::make('points')
                ->label('عدد النقاط')
                ->numeric()
                ->minValue(0)
                ->required()
                ->helperText('التغيير يسري على العمليات المستقبلية فقط. الإضافات السابقة تحفظ قيمتها الأصلية.'),
            Select::make('source')
                ->label('المصدر')
                ->options([
                    PointsTask::SOURCE_MANUAL => 'يدوي (يسجله المشرف)',
                    PointsTask::SOURCE_TIRE_RETURN => 'استرجاع مطاط (تلقائي)',
                    PointsTask::SOURCE_TIRE_TRANSFER => 'نقل مطاط (تلقائي)',
                ])
                ->default('manual')
                ->required(),
            Toggle::make('approves_automatically')->label('يُعتمد تلقائياً دون مراجعة'),
            Toggle::make('is_active')->label('مفعّلة')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('المهمة')->weight('semibold'),
                TextColumn::make('points')->label('النقاط')->numeric(),
                TextColumn::make('source')
                    ->label('المصدر')
                    ->formatStateUsing(fn (string $state): string => $state === PointsTask::SOURCE_MANUAL ? 'يدوي' : 'تلقائي (مطاط)'),
                IconColumn::make('approves_automatically')->label('تلقائي')->boolean(),
                IconColumn::make('is_active')->label('مفعّلة')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->label('تعديل'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePointsTasks::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('points.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('points.manage') ?? false;
    }
}
