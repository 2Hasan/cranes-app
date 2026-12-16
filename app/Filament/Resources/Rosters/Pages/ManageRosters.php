<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\Roster;
use App\Models\WorkGroup;
use App\Services\GroupRotation;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageRosters extends ManageRecords
{
    protected static string $resource = RosterResource::class;

    /** The group choice that makes a roster for every group. */
    private const ALL_GROUPS = 'all';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('إنشاء جدول مسودة')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => auth()->user()?->can('rosters.manage') ?? false)
                ->schema([
                    Select::make('work_group_id')
                        ->label('المجموعة')
                        ->options(fn (): array => [self::ALL_GROUPS => 'جميع المجموعات']
                            + WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                            if ($state !== self::ALL_GROUPS) {
                                return;
                            }

                            if (blank($get('cycle'))) {
                                $set('cycle', app(GroupRotation::class)->defaultCycle());
                            }

                            $this->fillPlaces($get, $set);
                        })
                        ->required(),
                    DatePicker::make('period_start')
                        ->label('من')
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) => $this->fillPlaces($get, $set))
                        ->required(),
                    DatePicker::make('period_end')->label('إلى')->native(false)->required(),
                    Section::make('ترتيب المجموعات')
                        ->description('اختر وش تسوي كل مجموعة في أول يوم، والباقي يمشي على الدورة.')
                        ->visible(fn (Get $get): bool => $get('work_group_id') === self::ALL_GROUPS)
                        ->schema(fn (): array => $this->arrangementFields()),
                    Toggle::make('fill_missing')
                        ->label('املأ الأيام الناقصة فقط (لا يُنشأ فوق جدول موجود)')
                        ->live()
                        ->default(false),
                    Toggle::make('replace_drafts')
                        ->label('احذف مسودات نفس الفترة وأنشئها من جديد')
                        ->helperText('تضيع التعديلات اليدوية التي فيها. الجدول المعتمد لا يتغير.')
                        ->visible(fn (Get $get): bool => $get('work_group_id') === self::ALL_GROUPS && ! $get('fill_missing'))
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    $from = Carbon::parse($data['period_start'])->toImmutable();
                    $to = Carbon::parse($data['period_end'])->toImmutable();
                    $fillMissing = (bool) ($data['fill_missing'] ?? false);
                    $generator = app(RosterGenerator::class);
                    $skipped = [];
                    $notes = [];

                    try {
                        if ($data['work_group_id'] === self::ALL_GROUPS) {
                            // One transaction, so a refused period also leaves the groups where they were.
                            ['rosters' => $rosters, 'skipped' => $skipped, 'notes' => $notes] = DB::transaction(function () use ($data, $from, $to, $fillMissing, $generator): array {
                                $rotation = app(GroupRotation::class);
                                $notes = $rotation->arrange($this->cycleKey($data['cycle'] ?? $rotation->defaultCycle()), $data['places'] ?? [], $from, auth()->user());

                                return [
                                    ...$generator->generateAll($from, $to, auth()->user(), $fillMissing, (bool) ($data['replace_drafts'] ?? false)),
                                    'notes' => $notes,
                                ];
                            });
                        } else {
                            $group = WorkGroup::query()->findOrFail($data['work_group_id']);
                            $rosters = $fillMissing
                                ? $generator->fillMissing($group, $from, $to, auth()->user())
                                : [$generator->generate($group, $from, $to, auth()->user())];
                        }
                    } catch (ValidationException $exception) {
                        $this->notifyNotCreated(collect($exception->errors())->flatten()->implode(' '));

                        return;
                    }

                    $reasons = [
                        ...$notes,
                        ...collect($skipped)->map(fn (string $reason, string $group): string => $group.': '.$reason)->values()->all(),
                    ];

                    if ($rosters === []) {
                        $this->notifyNotCreated($reasons === [] ? 'لا توجد مجموعات مفعّلة.' : implode(' • ', $reasons));

                        return;
                    }

                    $this->announce($rosters, $reasons);

                    $this->redirect(RosterResource::getUrl('view', ['record' => $rosters[0]]));
                }),
        ];
    }

    /** @return list<Select> The cycle, and each group's place on the first day. */
    private function arrangementFields(): array
    {
        $rotation = app(GroupRotation::class);
        $cycle = $rotation->defaultCycle();
        $places = $rotation->places($cycle, CarbonImmutable::today());

        return [
            Select::make('cycle')
                ->label('الدورة')
                ->options(fn (): array => $rotation->cycles())
                ->default($cycle)
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => $this->fillPlaces($get, $set))
                ->required(),
            ...$rotation->groups()
                ->map(fn (WorkGroup $group): Select => Select::make('places.'.$group->getKey())
                    ->label($group->name)
                    ->options(fn (Get $get): array => $rotation->placeOptions($this->cycleKey($get('cycle') ?? $cycle)))
                    ->default($places[$group->getKey()])
                    ->selectablePlaceholder(false)
                    ->required())
                ->values()
                ->all(),
        ];
    }

    /** Shows where the groups already are on the chosen first day, under the chosen cycle. */
    private function fillPlaces(Get $get, Set $set): void
    {
        if (blank($get('cycle'))) {
            return;
        }

        $from = filled($get('period_start')) ? Carbon::parse($get('period_start'))->toImmutable()->startOfDay() : CarbonImmutable::today();

        foreach (app(GroupRotation::class)->places($this->cycleKey($get('cycle')), $from) as $groupId => $place) {
            $set('places.'.$groupId, $place);
        }
    }

    private function cycleKey(int|string $cycle): int|string
    {
        return $cycle === GroupRotation::STANDARD ? $cycle : (int) $cycle;
    }

    private function notifyNotCreated(string $body): void
    {
        Notification::make()->title('لم يُنشأ الجدول')->body($body)->danger()->persistent()->send();
    }

    /**
     * Says what was made, and anything that will look missing on it.
     *
     * @param  non-empty-list<Roster>  $rosters
     * @param  list<string>  $notes
     */
    private function announce(array $rosters, array $notes): void
    {
        foreach ($rosters as $roster) {
            $blank = app(RosterGenerator::class)->blankDays($roster);

            if ($blank !== []) {
                $notes[] = sprintf(
                    '%s: %d يوماً بلا أسماء (أولها %s)، لأن أعضاءها أو نمطها يبدأ بعده.',
                    $roster->group->name,
                    count($blank),
                    $blank[0],
                );
            }
        }

        $ungrouped = Employee::query()
            ->shift()
            ->where('status', EmployeeStatus::Active)
            ->whereDoesntHave('groupAssignments', fn ($assignments) => $assignments
                ->whereNull('ends_on')
                ->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->count();

        if ($ungrouped > 0) {
            $notes[] = $ungrouped.' من موظفي النوبات ما لهم مجموعة، فما يطلعون في الجدول. أضفهم من «المجموعات» ← «الأعضاء».';
        }

        if (! CallSign::query()->where('is_active', true)->exists() && ! EmployeeCallSignPin::query()->where('enabled', true)->exists()) {
            $notes[] = 'لا توجد أسماء نداء بعد: أضفها من «أسماء النداء» ثم اضغط «توزيع النداءات».';
        }

        $notification = Notification::make()
            ->title(count($rosters) === 1 ? 'تم إنشاء الجدول المسودة' : 'المسودات جاهزة ('.count($rosters).')')
            ->body($notes === [] ? 'يمكنك مراجعتها وتعديلها قبل الاعتماد.' : implode(' • ', $notes));

        $notes === [] ? $notification->success() : $notification->warning()->persistent();

        $notification->send();
    }
}
