<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Filament\Resources\Rosters\RosterResource;
use App\Models\CallSign;
use App\Models\EmployeeCallSignPin;
use App\Models\Roster;
use App\Models\WorkGroup;
use App\Services\RosterGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Carbon;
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
                        ->required(),
                    DatePicker::make('period_start')->label('من')->native(false)->required(),
                    DatePicker::make('period_end')->label('إلى')->native(false)->required(),
                    Toggle::make('fill_missing')
                        ->label('املأ الأيام الناقصة فقط (لا يُنشأ فوق جدول موجود)')
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    $from = Carbon::parse($data['period_start'])->toImmutable();
                    $to = Carbon::parse($data['period_end'])->toImmutable();
                    $fillMissing = (bool) ($data['fill_missing'] ?? false);
                    $generator = app(RosterGenerator::class);
                    $skipped = [];

                    try {
                        if ($data['work_group_id'] === self::ALL_GROUPS) {
                            ['rosters' => $rosters, 'skipped' => $skipped] = $generator->generateAll($from, $to, auth()->user(), $fillMissing);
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

                    $reasons = collect($skipped)->map(fn (string $reason, string $group): string => $group.': '.$reason)->values()->all();

                    if ($rosters === []) {
                        $this->notifyNotCreated($reasons === [] ? 'لا توجد مجموعات مفعّلة.' : implode(' • ', $reasons));

                        return;
                    }

                    $this->announce($rosters, $reasons);

                    $this->redirect(RosterResource::getUrl('view', ['record' => $rosters[0]]));
                }),
        ];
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
