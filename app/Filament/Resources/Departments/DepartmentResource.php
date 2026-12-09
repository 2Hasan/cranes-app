<?php

namespace App\Filament\Resources\Departments;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Departments\Pages\ManageDepartments;
use App\Filament\Resources\Departments\RelationManagers\SectionsRelationManager;
use App\Models\Department;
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

class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    protected static ?string $modelLabel = 'إدارة';

    protected static ?string $pluralModelLabel = 'الإدارات والأقسام';

    protected static ?string $navigationLabel = 'الإدارات والأقسام';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::People;

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('اسم الإدارة')
                ->required()
                ->maxLength(120)
                ->unique(table: Department::class, column: 'name', ignoreRecord: true),
            Toggle::make('is_active')
                ->label('مفعّلة')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(Department::query()->withCount('sections'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('الإدارة')
                    ->weight('semibold')
                    ->searchable(),
                TextColumn::make('sections_count')
                    ->label('عدد الأقسام')
                    ->numeric(),
                IconColumn::make('is_active')
                    ->label('مفعّلة')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            SectionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDepartments::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('employees.view') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('employees.manage') ?? false;
    }
}
