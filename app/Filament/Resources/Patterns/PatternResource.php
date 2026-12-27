<?php

namespace App\Filament\Resources\Patterns;

use App\Enums\AdminNavigation;
use App\Filament\Resources\Patterns\Pages\ManagePatterns;
use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\Pattern;
use App\Models\PatternStep;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Services\PatternAssignments;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PatternResource extends Resource
{
    /** A day of the cycle in the form is «shift:» and the shift's id, or «off:» and the name of the day off. */
    private const SHIFT = 'shift';

    private const DAY_OFF = 'off';

    protected static ?string $model = Pattern::class;

    protected static ?string $modelLabel = 'نمط دوام';

    protected static ?string $pluralModelLabel = 'أنماط الدوام';

    protected static ?string $navigationLabel = 'أنماط الدوام';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 5;

    /** @return array<int, Component> */
    public static function components(): array
    {
        return [
            TextInput::make('name')
                ->label('اسم النمط')
                ->required()
                ->maxLength(80),
            Toggle::make('is_active')
                ->label('مفعّل')
                ->default(true),
            Repeater::make('steps')
                ->label('خطوات الدورة (الخطوة الأولى تقع في يوم التاريخ المرجعي)')
                ->schema([
                    Select::make('kind')
                        ->label('اليوم')
                        ->options(fn (): array => self::dayOptions())
                        ->live()
                        ->required(),
                    TextInput::make('off_label')
                        ->label('اسم اليوم')
                        ->visible(fn (Get $get): bool => $get('kind') === self::DAY_OFF)
                        ->required()
                        ->maxLength(40),
                ])
                ->columns(2)
                ->minItems(1)
                ->required()
                ->reorderable()
                ->defaultItems(2),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('النمط')->weight('semibold')->searchable(),
                TextColumn::make('versions_count')->label('عدد الإصدارات')->counts('versions'),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->schema(self::components())
                    ->fillForm(fn (Pattern $record): array => [
                        'name' => $record->name,
                        'is_active' => $record->is_active,
                        'steps' => $record->versions()->orderByDesc('version_no')->first()?->steps
                            ?->map(self::dayState(...))->all() ?? [],
                    ])
                    ->using(fn (Pattern $record, array $data): Pattern => self::save($record, $data)),
                Action::make('deletePattern')
                    ->label('حذف')
                    ->color('danger')
                    ->visible(fn (): bool => auth()->user()?->can('patterns.manage') ?? false)
                    ->requiresConfirmation()
                    ->modalDescription('يُحذف النمط وكل إصداراته. لا يُحذف نمط مستخدم في مجموعة أو في نمط خاص.')
                    ->action(function (Pattern $record): void {
                        $versionIds = $record->versions()->pluck('id');

                        $inUse = GroupPattern::query()->whereIn('pattern_version_id', $versionIds)->exists()
                            || EmployeePatternOverride::query()->whereIn('pattern_version_id', $versionIds)->exists();

                        if ($inUse) {
                            Notification::make()->title('لم يُحذف النمط')->body('النمط مستخدم في مجموعة أو في نمط خاص. أزله من المجموعات أولاً.')->danger()->persistent()->send();

                            return;
                        }

                        $record->versions()->delete();
                        $record->delete();

                        Notification::make()->title('تم حذف النمط')->success()->send();
                    }),
            ]);
    }

    /**
     * Saves through the service: a pattern in use gets a new version, so old rosters keep the steps they used.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(?Pattern $pattern, array $data): Pattern
    {
        return app(PatternAssignments::class)->savePattern(
            $pattern,
            $data['name'],
            array_map(self::step(...), $data['steps'] ?? []),
            (bool) ($data['is_active'] ?? true),
        );
    }

    /** @return array<string, array<string, string>> A day of the cycle: one of the shifts, or a day off by its name. */
    private static function dayOptions(): array
    {
        $shifts = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id');

        return [
            'نوبة' => $shifts->mapWithKeys(fn (string $name, int $id): array => [self::SHIFT.':'.$id => $name])->all(),
            'بلا نوبة' => [
                self::DAY_OFF.':'.RosterEntry::REST => RosterEntry::REST,
                self::DAY_OFF.':'.RosterEntry::CYCLE_DAY_OFF => RosterEntry::CYCLE_DAY_OFF,
                self::DAY_OFF => 'اسم آخر',
            ],
        ];
    }

    /** @return array{kind: string, off_label: ?string} A saved step as the form shows it. */
    private static function dayState(PatternStep $step): array
    {
        return match (true) {
            ! $step->isOff() => ['kind' => self::SHIFT.':'.$step->shift_type_id, 'off_label' => null],
            in_array($step->off_label ?? RosterEntry::REST, [RosterEntry::REST, RosterEntry::CYCLE_DAY_OFF], true) => [
                'kind' => self::DAY_OFF.':'.($step->off_label ?? RosterEntry::REST),
                'off_label' => null,
            ],
            default => ['kind' => self::DAY_OFF, 'off_label' => $step->off_label],
        };
    }

    /**
     * @param  array{kind: string, off_label?: ?string}  $day
     * @return array{shift_type_id: ?int, off_label: ?string}
     */
    private static function step(array $day): array
    {
        [$kind, $value] = [...explode(':', $day['kind'], 2), null];

        return $kind === self::SHIFT
            ? ['shift_type_id' => (int) $value, 'off_label' => null]
            : ['shift_type_id' => null, 'off_label' => $value ?? $day['off_label'] ?? null];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePatterns::route('/'),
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
