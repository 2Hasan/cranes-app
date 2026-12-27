<?php

namespace App\Filament\Resources\WorkGroups;

use App\Enums\AdminNavigation;
use App\Enums\EmployeeStatus;
use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\GroupMinStaff;
use App\Models\GroupPattern;
use App\Models\PatternVersion;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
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
            TextInput::make('max_concurrent_leaves')
                ->label('الحد الأقصى للمجازين في اليوم')
                ->helperText('مثال: 17 موظفاً والحد الأدنى 15 يعني الحد 2. اتركه فارغاً لاستخدام الحد الافتراضي من إعدادات الموارد.')
                ->numeric()
                ->minValue(0)
                ->nullable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $today = now()->toDateString();

        return $table
            ->query(WorkGroup::query()->with(['patterns.version.pattern.versions', 'patterns.version.steps.shiftType'])->withCount(['assignments as active_members' => fn (Builder $assignments) => $assignments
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
                TextColumn::make('pattern')
                    ->label('نمط الدوام')
                    ->state(fn (WorkGroup $record): ?string => self::patternToday($record)?->version->pattern->name)
                    ->description(fn (WorkGroup $record): ?string => self::patternText($record))
                    ->placeholder('بلا نمط')
                    ->wrap(),
                IconColumn::make('is_active')
                    ->label('مفعّلة')
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('members')
                    ->label('الأعضاء')
                    ->modalHeading(fn (WorkGroup $record): string => 'أعضاء '.$record->name)
                    ->color('gray')
                    ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false)
                    ->schema(fn (WorkGroup $record): array => [
                        Placeholder::make('current')
                            ->label('الأعضاء الحاليون')
                            ->content(fn (): string => self::membersText($record)),
                        Placeholder::make('upcoming')
                            ->label('ينضمون لاحقاً')
                            ->content(fn (): string => self::upcomingText($record))
                            ->visible(fn (): bool => self::upcomingText($record) !== ''),
                        Select::make('remove_ids')
                            ->label('إخراج من المجموعة')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => self::currentMemberOptions($record))
                            ->helperText('يخرج الموظف من المجموعة من تاريخ الإخراج.'),
                        DatePicker::make('ends_on')
                            ->label('تاريخ الإخراج')
                            ->native(false)
                            ->default(now()),
                        Select::make('employee_ids')
                            ->label('إضافة موظفين')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => self::availableEmployees())
                            ->helperText('يظهر هنا موظفو النوبات الذين ليسوا في مجموعة حالياً.'),
                        DatePicker::make('starts_on')
                            ->label('يبدأ التعيين من')
                            ->native(false)
                            ->default(now()),
                    ])
                    ->action(function (WorkGroup $record, array $data): void {
                        $removed = 0;

                        try {
                            foreach (Employee::query()->whereIn('id', $data['remove_ids'] ?? [])->orderBy('full_name')->get() as $employee) {
                                app(GroupMembership::class)->release(
                                    $employee,
                                    $record,
                                    CarbonImmutable::parse($data['ends_on'] ?? now()->toDateString()),
                                    'إخراج من شاشة المجموعة',
                                );
                                $removed++;
                            }
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُخرج الموظف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        $added = 0;
                        $skipped = [];

                        foreach (Employee::query()->whereIn('id', $data['employee_ids'] ?? [])->orderBy('full_name')->get() as $employee) {
                            try {
                                app(GroupMembership::class)->assign(
                                    employee: $employee,
                                    group: $record,
                                    startsOn: CarbonImmutable::parse($data['starts_on']),
                                    approver: auth()->user(),
                                );
                                $added++;
                            } catch (ValidationException $exception) {
                                $skipped[] = $employee->full_name;
                            }
                        }

                        $notification = Notification::make()->title('أُضيف '.$added.' وأُخرج '.$removed.' من المجموعة');

                        if ($skipped !== []) {
                            $notification->body('لم يُضَف: '.implode('، ', $skipped))->warning();
                        } else {
                            $notification->success();
                        }

                        $notification->send();
                    }),
                Action::make('pattern')
                    ->label('نمط الدوام')
                    ->modalHeading(fn (WorkGroup $record): string => 'نمط دوام '.$record->name)
                    ->fillForm(fn (WorkGroup $record): array => [
                        'pattern_version_id' => self::patternToday($record)?->pattern_version_id,
                        'anchor_date' => self::patternToday($record)?->anchor_date->toDateString(),
                        'starts_on' => now()->toDateString(),
                    ])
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
                ActionGroup::make([
                    EditAction::make()
                        ->label('تعديل')
                        ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false),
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
                ]),
            ])
            ->emptyStateHeading('لا توجد مجموعات بعد')
            ->emptyStateDescription('المجموعة فريق يعمل على النوبة نفسها، ويجمع جدول النوبات كل المجموعات. أنشئ المجموعات، ثم أضف أعضاء كل مجموعة من زر «الأعضاء».')
            ->emptyStateIcon(Heroicon::OutlinedUserGroup);
    }

    /** The cycle the group follows today, or the first one still to come. */
    private static function patternToday(WorkGroup $group): ?GroupPattern
    {
        $patterns = $group->patterns->sortBy('starts_on');

        return $patterns->last(fn (GroupPattern $pattern): bool => $pattern->starts_on->lte(today())) ?? $patterns->first();
    }

    /** The days of the group's cycle, then the next one it changes to, and whether its cycle was edited since. */
    private static function patternText(WorkGroup $group): ?string
    {
        $today = self::patternToday($group);

        if ($today === null) {
            return null;
        }

        $next = $group->patterns->sortBy('starts_on')->first(fn (GroupPattern $pattern): bool => $pattern->starts_on->gt($today->starts_on));
        $isOutdated = $today->version->pattern->versions->max('version_no') > $today->version->version_no;

        return implode('. ', array_filter([
            implode(' ← ', $today->version->dayNames()),
            $next === null ? null : 'من '.$next->starts_on->format('j/n/Y').': '.$next->version->pattern->name,
            $isOutdated ? 'عُدّل هذا النمط بعد تعيينه، ويسري تعديله على الجدول القادم' : null,
        ]));
    }

    /** Members of the group today, for the removal picker. */
    private static function currentMemberOptions(WorkGroup $group): array
    {
        $today = now()->toDateString();

        return Employee::query()
            ->whereHas('groupAssignments', fn (Builder $assignments) => $assignments
                ->where('work_group_id', $group->getKey())
                ->whereDate('starts_on', '<=', $today)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->orderBy('full_name')
            ->pluck('full_name', 'id')
            ->all();
    }

    /** Active shift employees who are not placed in any group today. */
    private static function availableEmployees(): array
    {
        $today = now()->toDateString();

        return Employee::query()
            ->shift()
            ->where('status', EmployeeStatus::Active)
            ->whereDoesntHave('groupAssignments', fn (Builder $assignments) => $assignments
                ->whereDate('starts_on', '<=', $today)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->orderBy('full_name')
            ->pluck('full_name', 'id')
            ->all();
    }

    /** The names of the group's members today, for the members dialog. */
    private static function membersText(WorkGroup $group): string
    {
        $today = now()->toDateString();

        $names = Employee::query()
            ->whereHas('groupAssignments', fn (Builder $assignments) => $assignments
                ->where('work_group_id', $group->getKey())
                ->whereDate('starts_on', '<=', $today)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->orderBy('full_name')
            ->pluck('full_name');

        return $names->isEmpty() ? 'لا يوجد أعضاء بعد.' : $names->implode('، ');
    }

    /** Those assigned to the group from a later day, each with that day. They are on its rosters from then on. */
    private static function upcomingText(WorkGroup $group): string
    {
        return $group->assignments()
            ->whereDate('starts_on', '>', now()->toDateString())
            ->whereHas('employee')
            ->with('employee')
            ->orderBy('starts_on')
            ->get()
            ->map(fn (EmployeeGroupAssignment $assignment): string => $assignment->employee->full_name.' (من '.$assignment->starts_on->format('j/n/Y').')')
            ->implode('، ');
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
