<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\CallSign;
use App\Models\EmployeeCallSignPin;
use App\Models\EmployeeGroupAssignment;
use App\Models\Roster;
use App\Models\RosterVersion;
use App\Models\WorkGroup;
use App\Services\GroupRotation;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The rosters, one for each period. Creating one always makes it for all the groups together. */
class ManageRosters extends ManageRecords
{
    protected static string $resource = RosterResource::class;

    private const THIS_MONTH = 'this';

    private const NEXT_MONTH = 'next';

    private const OTHER_PERIOD = 'other';

    /** Every group on the cycle set for it, or all of them on one. */
    private const OWN_CYCLES = 'own';

    private const ONE_CYCLE = 'one';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('إنشاء جدول')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => auth()->user()?->can('rosters.manage') ?? false)
                ->modalHeading('إنشاء جدول لكل المجموعات')
                ->modalSubmitActionLabel('إنشاء الجدول')
                ->fillForm(fn (): array => $this->suggestion())
                ->schema(fn (): array => [
                    ToggleButtons::make('period')
                        ->label('الفترة')
                        ->options([
                            self::THIS_MONTH => 'هذا الشهر',
                            self::NEXT_MONTH => 'الشهر القادم',
                            self::OTHER_PERIOD => 'فترة أخرى',
                        ])
                        ->inline()
                        ->live()
                        ->afterStateUpdated(fn (?string $state, Get $get, Set $set) => $this->fillPeriod($state, $get, $set)),
                    Grid::make(['default' => 2])->schema([
                        DatePicker::make('period_start')
                            ->label('من')
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $set('period', self::OTHER_PERIOD);
                                $this->fillPlaces($get, $set);
                            })
                            ->required(),
                        DatePicker::make('period_end')
                            ->label('إلى')
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('period', self::OTHER_PERIOD))
                            ->afterOrEqual('period_start')
                            ->required(),
                    ]),
                    Placeholder::make('overview')
                        ->label('ما سيشمله الجدول')
                        ->hiddenLabel()
                        ->content(fn (Get $get): string => $this->overview($get('period_start'), $get('period_end'))),
                    Section::make('نمط الدوام')
                        ->compact()
                        ->schema($this->arrangementFields()),
                    Toggle::make('replace_drafts')
                        ->label('إعادة إنشاء المسودة الموجودة في هذه الفترة')
                        ->helperText('تُحذف التعديلات اليدوية التي فيها. الجدول المعتمد لا يتغير.')
                        ->visible(fn (Get $get): bool => $this->hasDraftInside($get('period_start'), $get('period_end'))),
                ])
                ->action(function (array $data, Action $action): void {
                    $from = CarbonImmutable::parse($data['period_start'])->startOfDay();
                    $to = CarbonImmutable::parse($data['period_end'])->startOfDay();

                    try {
                        // One transaction, so a refused period also leaves the groups where they were.
                        $result = DB::transaction(function () use ($data, $from, $to): array {
                            $rotation = app(GroupRotation::class);
                            $notes = ($data['arrangement'] ?? self::ONE_CYCLE) === self::OWN_CYCLES
                                ? $rotation->keepOwn($from, $to, auth()->user())
                                : $rotation->arrange($this->cycleKey($data['cycle'] ?? $rotation->defaultCycle()), $data['places'] ?? [], $from, $to, auth()->user());
                            $result = app(RosterGenerator::class)->generateAll($from, $to, auth()->user(), (bool) ($data['replace_drafts'] ?? false));

                            if ($result['created'] + $result['added'] === 0) {
                                throw ValidationException::withMessages(['period_start' => $this->whyNothingWasMade($result)]);
                            }

                            return [...$result, 'notes' => $notes];
                        });
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('لم يُنشأ الجدول')
                            ->body(collect($exception->errors())->flatten()->implode(' '))
                            ->danger()
                            ->persistent()
                            ->send();

                        $action->halt();

                        return;
                    }

                    $this->announce($result);

                    $this->redirect(RosterResource::getUrl('view', ['record' => $result['rosters'][0]]));
                }),
        ];
    }

    /**
     * What the window opens on: from the day after the last roster, or from today, to the end of that month, with each
     * group on its own cycle, where that has it.
     *
     * @return array{period: string, period_start: string, period_end: string, arrangement: string, cycle: int|string, places: array<int, int>, replace_drafts: bool}
     */
    private function suggestion(): array
    {
        $rotation = app(GroupRotation::class);
        $from = $this->firstOpenDay();
        $cycle = $rotation->defaultCycle();

        return [
            'period' => match (true) {
                $from->isSameMonth(CarbonImmutable::today()) => self::THIS_MONTH,
                $from->isSameDay(CarbonImmutable::today()->addMonthNoOverflow()->startOfMonth()) => self::NEXT_MONTH,
                default => self::OTHER_PERIOD,
            },
            'period_start' => $from->toDateString(),
            'period_end' => $from->endOfMonth()->toDateString(),
            'arrangement' => $rotation->hasOwn() ? self::OWN_CYCLES : self::ONE_CYCLE,
            'cycle' => $cycle,
            'places' => $rotation->places($cycle, $from),
            'replace_drafts' => false,
        ];
    }

    private function firstOpenDay(): CarbonImmutable
    {
        $last = Roster::query()->max('period_end');
        $today = CarbonImmutable::today();

        return $last === null ? $today : CarbonImmutable::parse($last)->startOfDay()->addDay()->max($today);
    }

    private function fillPeriod(?string $period, Get $get, Set $set): void
    {
        $today = CarbonImmutable::today();

        if ($period === self::THIS_MONTH) {
            $from = $this->firstOpenDay();
            $from = $from->isSameMonth($today) ? $from : $today;
        } elseif ($period === self::NEXT_MONTH) {
            $from = $today->addMonthNoOverflow()->startOfMonth();
        } else {
            return;
        }

        $set('period_start', $from->toDateString());
        $set('period_end', $from->endOfMonth()->toDateString());
        $this->fillPlaces($get, $set);
    }

    /**
     * Whether each group keeps its own cycle, which is shown, or all of them go on one: the cycle when there is more
     * than one, and each group's place on the first day.
     *
     * @return list<Component>
     */
    private function arrangementFields(): array
    {
        $rotation = app(GroupRotation::class);
        $cycles = $rotation->cycles();
        $cycle = $rotation->defaultCycle();
        $isOne = fn (Get $get): bool => $get('arrangement') === self::ONE_CYCLE;

        return [
            ToggleButtons::make('arrangement')
                ->label('نمط الدوام')
                ->hiddenLabel()
                ->options([self::OWN_CYCLES => 'نمط كل مجموعة', self::ONE_CYCLE => 'نمط واحد للكل'])
                ->inline()
                ->live()
                ->visible($rotation->hasOwn()),
            Placeholder::make('own_cycles')
                ->label('أول يوم لكل مجموعة على نمطها')
                ->content(fn (Get $get): View => view('filament.rosters.own-cycles', ['groups' => $rotation->own($this->firstDay($get))]))
                ->visible(fn (Get $get): bool => ! $isOne($get)),
            Select::make('cycle')
                ->label('النمط')
                ->options($cycles)
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => $this->fillPlaces($get, $set))
                ->visible(fn (Get $get): bool => $isOne($get) && count($cycles) > 1)
                ->required(),
            Grid::make(['default' => 2, 'sm' => 3])->visible($isOne)->schema($rotation->groups()
                ->map(fn (WorkGroup $group): Select => Select::make('places.'.$group->getKey())
                    ->label($group->name)
                    ->options(fn (Get $get): array => $rotation->placeOptions($this->cycleKey($get('cycle') ?? $cycle)))
                    ->selectablePlaceholder(false)
                    ->required())
                ->values()
                ->all()),
            Placeholder::make('places_hint')
                ->hiddenLabel()
                ->content('هذه نوبة كل مجموعة في أول يوم، وتكمل بقية الأيام على النمط.')
                ->visible($isOne),
        ];
    }

    private function firstDay(Get $get): CarbonImmutable
    {
        return filled($get('period_start')) ? CarbonImmutable::parse($get('period_start'))->startOfDay() : CarbonImmutable::today();
    }

    /** Shows where the groups already are on the chosen first day, under the chosen cycle. */
    private function fillPlaces(Get $get, Set $set): void
    {
        $rotation = app(GroupRotation::class);

        foreach ($rotation->places($this->cycleKey($get('cycle') ?? $rotation->defaultCycle()), $this->firstDay($get)) as $groupId => $place) {
            $set('places.'.$groupId, $place);
        }
    }

    private function cycleKey(int|string $cycle): int|string
    {
        return $cycle === GroupRotation::STANDARD ? $cycle : (int) $cycle;
    }

    /** What the chosen period gives: its days, the groups and people on it, and the days left out of it. */
    private function overview(?string $start, ?string $end): string
    {
        if (blank($start) || blank($end) || $end < $start) {
            return 'اختر أول يوم وآخر يوم.';
        }

        $from = CarbonImmutable::parse($start)->startOfDay();
        $to = CarbonImmutable::parse($end)->startOfDay();
        $groups = app(GroupRotation::class)->groups();
        $people = EmployeeGroupAssignment::query()
            ->whereIn('work_group_id', $groups->modelKeys())
            ->whereHas('employee', fn (Builder $employees) => $employees->where('status', EmployeeStatus::Active))
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from->toDateString()))
            ->distinct()
            ->count('employee_id');
        $covered = $this->rostersIn($start, $end)->selectRaw('min(period_start) as first_day, max(period_end) as last_day')->first();

        return sprintf('عدد الأيام: %d، المجموعات: %d، الموظفون: %d.', (int) $from->diffInDays($to) + 1, $groups->count(), $people)
            .($covered?->first_day === null ? '' : sprintf(
                ' يوجد جدول من %s إلى %s، وأيامه لا تتكرر.',
                CarbonImmutable::parse($covered->first_day)->format('j/n'),
                CarbonImmutable::parse($covered->last_day)->format('j/n'),
            ));
    }

    private function hasDraftInside(?string $start, ?string $end): bool
    {
        return filled($start) && filled($end) && $this->rostersIn($start, $end)
            ->whereDate('period_start', '>=', $start)
            ->whereDate('period_end', '<=', $end)
            ->whereDoesntHave('versions', fn (Builder $versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->exists();
    }

    /** @return Builder<Roster> The rosters with a day in the period. */
    private function rostersIn(string $start, string $end): Builder
    {
        return Roster::query()->whereDate('period_start', '<=', $end)->whereDate('period_end', '>=', $start);
    }

    /** @param  array{rosters: list<Roster>, skipped: array<string, string>}  $result */
    private function whyNothingWasMade(array $result): string
    {
        if ($result['rosters'] === [] && $result['skipped'] !== []) {
            return collect($result['skipped'])->map(fn (string $reason, string $group): string => $group.': '.$reason)->implode(' ');
        }

        return app(GroupRotation::class)->groups()->isEmpty()
            ? 'لا توجد مجموعات فيها أعضاء. أضف الأعضاء من «المجموعات» أولاً.'
            : 'كل أيام هذه الفترة لها جدول. افتحه من القائمة، أو اختر فترة أخرى.';
    }

    /**
     * Says what was made, and anything that will look missing on it.
     *
     * @param  array{rosters: list<Roster>, skipped: array<string, string>, notes: list<string>}  $result
     */
    private function announce(array $result): void
    {
        $notes = [
            ...$result['notes'],
            ...collect($result['skipped'])->map(fn (string $reason, string $group): string => $group.': '.$reason)->values()->all(),
        ];

        foreach ($result['rosters'] as $roster) {
            $blank = app(RosterGenerator::class)->blankDays($roster);

            if ($blank !== []) {
                $notes[] = sprintf(
                    '%s: %d من الأيام بلا أسماء (أولها %s)، لأن أعضاءها ينضمون بعدها.',
                    $roster->group->name,
                    count($blank),
                    CarbonImmutable::parse($blank[0])->format('j/n'),
                );
            }
        }

        if (! CallSign::query()->where('is_active', true)->exists() && ! EmployeeCallSignPin::query()->where('enabled', true)->exists()) {
            $notes[] = 'لا توجد أسماء نداء بعد. أضفها من «أسماء النداء»، ثم وزّعها من «المزيد» في صفحة الجدول.';
        }

        $notification = Notification::make()
            ->title('أُنشئ الجدول لكل المجموعات')
            ->body($notes === [] ? 'راجعه وعدّل عليه، ثم اعتمده.' : implode(' ', $notes));

        $notes === [] ? $notification->success() : $notification->warning()->persistent();

        $notification->send();
    }
}
