<?php

namespace App\Filament\Resources\WorkGroups;

use App\Enums\AdminNavigation;
use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\GroupMinStaff;
use App\Models\PatternVersion;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\PatternAssignments;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class WorkGroupResource extends Resource
{
    protected static ?string $model = WorkGroup::class;

    protected static ?string $modelLabel = 'مجموعة';

    protected static ?string $pluralModelLabel = 'المجموعات';

    protected static ?string $navigationLabel = 'المجموعات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::People;

    protected static ?int $navigationSort = 3;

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
                Action::make('pattern')
                    ->label('نمط الدوام')
                    ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false)
                    ->schema([
                        Select::make('pattern_version_id')
                            ->label('النمط')
                            ->options(fn (): array => PatternVersion::query()
                                ->with('pattern')
                                ->orderByDesc('version_no')
                                ->get()
                                ->mapWithKeys(fn (PatternVersion $version): array => [
                                    $version->getKey() => $version->pattern->name.' (الإصدار '.$version->version_no.')',
                                ])
                                ->all())
                            ->required()
                            ->searchable(),
                        DatePicker::make('anchor_date')
                            ->label('تاريخ بداية الدورة (الخطوة الأولى)')
                            ->native(false)
                            ->required(),
                        DatePicker::make('starts_on')
                            ->label('يسري من تاريخ')
                            ->native(false)
                            ->required()
                            ->helperText('لا يمكن أن يكون في الماضي، ولا يغيّر الجداول السابقة.'),
                    ])
                    ->action(function (WorkGroup $record, array $data): void {
                        try {
                            app(PatternAssignments::class)->assignGroup(
                                $record,
                                PatternVersion::query()->findOrFail($data['pattern_version_id']),
                                CarbonImmutable::parse($data['anchor_date']),
                                CarbonImmutable::parse($data['starts_on']),
                                auth()->user(),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُحفظ النمط')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم تعيين نمط الدوام')->success()->send();
                    }),
                Action::make('minimums')
                    ->label('الحد الأدنى')
                    ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false)
                    ->schema(function (WorkGroup $record): array {
                        $current = GroupMinStaff::query()->where('work_group_id', $record->getKey())->pluck('minimum', 'shift_type_id');

                        return ShiftType::query()
                            ->where('is_active', true)
                            ->orderBy('starts_at')
                            ->get()
                            ->map(fn (ShiftType $shift): TextInput => TextInput::make('min_'.$shift->getKey())
                                ->label('الحد الأدنى في '.$shift->name)
                                ->numeric()
                                ->minValue(0)
                                ->default($current[$shift->getKey()] ?? 0))
                            ->all();
                    })
                    ->action(function (WorkGroup $record, array $data): void {
                        $minimums = [];

                        foreach ($data as $key => $value) {
                            if (str_starts_with($key, 'min_')) {
                                $minimums[(int) substr($key, 4)] = (int) $value;
                            }
                        }

                        app(PatternAssignments::class)->setMinimums($record, $minimums);

                        Notification::make()->title('تم حفظ الحد الأدنى')->success()->send();
                    }),
            ])
            ->emptyStateHeading('لا توجد مجموعات بعد')
            ->emptyStateDescription('المجموعة فريق له جدول واحد. أنشئ مجموعة، ثم عيّن لها نمط دوام من زر «نمط الدوام».')
            ->emptyStateIcon(Heroicon::OutlinedUserGroup);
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
