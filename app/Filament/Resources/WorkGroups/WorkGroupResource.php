<?php

namespace App\Filament\Resources\WorkGroups;

use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\WorkGroup;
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
use Illuminate\Database\Eloquent\Builder;

class WorkGroupResource extends Resource
{
    protected static ?string $model = WorkGroup::class;

    protected static ?string $modelLabel = 'مجموعة';

    protected static ?string $pluralModelLabel = 'المجموعات';

    protected static ?string $navigationLabel = 'المجموعات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('اسم المجموعة')
                ->required()
                ->maxLength(80)
                ->unique(table: WorkGroup::class, column: 'name', ignoreRecord: true),
            Toggle::make('is_active')
                ->label('مفعّلة')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        $today = now()->toDateString();

        return $table
            ->query(WorkGroup::query()->withCount(['assignments as active_members' => fn (Builder $assignments) => $assignments
                ->whereDate('starts_on', '<=', $today)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('المجموعة')
                    ->weight('semibold')
                    ->searchable(),
                TextColumn::make('active_members')
                    ->label('عدد الأعضاء')
                    ->numeric(),
                IconColumn::make('is_active')
                    ->label('مفعّلة')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageWorkGroups::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('groups.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('groups.manage') ?? false;
    }
}
