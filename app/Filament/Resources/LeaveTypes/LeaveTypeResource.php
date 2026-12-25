<?php

namespace App\Filament\Resources\LeaveTypes;

use App\Enums\AdminNavigation;
use App\Filament\Resources\LeaveTypes\Pages\ManageLeaveTypes;
use App\Models\LeaveType;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class LeaveTypeResource extends Resource
{
    protected static ?string $model = LeaveType::class;

    protected static ?string $modelLabel = 'نوع إجازة';

    protected static ?string $pluralModelLabel = 'أنواع الإجازات';

    protected static ?string $navigationLabel = 'أنواع الإجازات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Leave;

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('الاسم')
                ->required()
                ->maxLength(80),
            TextInput::make('code')
                ->label('الرمز الداخلي')
                ->required()
                ->alphaDash()
                ->maxLength(40)
                ->unique(table: LeaveType::class, column: 'code', ignoreRecord: true),
            Select::make('unit')
                ->label('وحدة القياس')
                ->options(['days' => 'أيام', 'hours' => 'ساعات'])
                ->default('days')
                ->required(),
            Toggle::make('has_balance')
                ->label('له رصيد مستقل'),
            Toggle::make('requires_attachment')
                ->label('يحتاج مستنداً مرفقاً'),
            Select::make('approver_role')
                ->label('يعتمده')
                ->options(['supervisor' => 'المشرف', 'admin' => 'مدير النظام'])
                ->default('supervisor')
                ->required(),
            Select::make('color')
                ->label('اللون')
                ->options([
                    'teal' => 'فيروزي',
                    'rose' => 'وردي',
                    'gray' => 'رمادي',
                    'indigo' => 'نيلي',
                    'amber' => 'كهرماني',
                    'emerald' => 'أخضر',
                ])
                ->default('gray')
                ->required(),
            Toggle::make('is_active')
                ->label('مفعّل')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('النوع')->weight('semibold'),
                IconColumn::make('has_balance')->label('رصيد')->boolean(),
                IconColumn::make('requires_attachment')->label('مستند')->boolean(),
                TextColumn::make('approver_role')
                    ->label('يعتمده')
                    ->formatStateUsing(fn (string $state): string => $state === 'admin' ? 'مدير النظام' : 'المشرف'),
                IconColumn::make('is_active')->label('مفعّل')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->label('تعديل'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLeaveTypes::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('leave.approve') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('settings.manage') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return self::canCreate();
    }
}
