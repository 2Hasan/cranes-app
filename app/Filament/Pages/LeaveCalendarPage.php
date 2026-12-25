<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Models\WorkGroup;
use App\Services\LeaveCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The leave calendar: the month's grid of who is on leave each day, and the year at a glance.
 */
class LeaveCalendarPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Leave;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'تقويم الإجازات';

    protected static ?string $title = 'تقويم الإجازات';

    protected static ?string $slug = 'leave-calendar';

    protected string $view = 'filament.pages.leave-calendar';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('leave.approve') ?? false;
    }

    public function mount(): void
    {
        $this->data = [
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'group_id' => null,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('year')
                ->label('السنة')
                ->options(fn (): array => collect(range((int) now()->year - 2, (int) now()->year + 2))
                    ->mapWithKeys(fn (int $year): array => [$year => (string) $year])
                    ->all())
                ->live()
                ->required(),
            Select::make('month')
                ->label('الشهر')
                ->options(fn (): array => collect(range(1, 12))
                    ->mapWithKeys(fn (int $month): array => [$month => CarbonImmutable::create(2000, $month, 1)->translatedFormat('F')])
                    ->all())
                ->live()
                ->required(),
            Select::make('group_id')
                ->label('المجموعة')
                ->options(fn (): array => WorkGroup::query()->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder('كل المجموعات')
                ->live()
                ->searchable(),
        ])->columns(['default' => 1, 'sm' => 3])->statePath('data');
    }

    /** @return array{month: string, limit: ?int, days: list<array<string, mixed>>} */
    public function monthView(): array
    {
        return app(LeaveCalendar::class)->month($this->month(), $this->group());
    }

    /** @return list<array{month: string, requests: int}> */
    public function yearView(): array
    {
        return app(LeaveCalendar::class)->year((int) ($this->data['year'] ?? now()->year));
    }

    /** @return list<string> */
    public function weekdayLabels(): array
    {
        return ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    }

    private function month(): CarbonImmutable
    {
        return CarbonImmutable::create(
            (int) ($this->data['year'] ?? now()->year),
            (int) ($this->data['month'] ?? now()->month),
            1,
        );
    }

    private function group(): ?WorkGroup
    {
        $id = $this->data['group_id'] ?? null;

        return $id === null ? null : WorkGroup::query()->find($id);
    }
}
