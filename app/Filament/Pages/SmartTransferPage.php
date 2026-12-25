<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Models\Employee;
use App\Models\WorkGroup;
use App\Services\GroupTransfers;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class SmartTransferPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'النقل الذكي';

    protected static ?string $title = 'النقل الذكي بين المجموعات';

    protected string $view = 'filament.pages.smart-transfer';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->content->fill();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('transfers.approve') ?? false;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('employee_id')
                ->label('الموظف')
                ->options(fn (): array => Employee::query()->shift()->orderBy('full_name')->pluck('full_name', 'id')->all())
                ->searchable()
                ->live()
                ->required(),
            Select::make('work_group_id')
                ->label('المجموعة الجديدة')
                ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->live()
                ->required(),
            DatePicker::make('effective_on')
                ->label('يسري من تاريخ')
                ->native(false)
                ->live()
                ->required(),
            Toggle::make('keep_personal_pattern')
                ->label('الاحتفاظ بالنمط الخاص للموظف')
                ->live(),
            Textarea::make('reason')
                ->label('سبب النقل')
                ->required()
                ->maxLength(500),
        ])->statePath('data');
    }

    public function confirmAction(): Action
    {
        return Action::make('confirm')
            ->label('تأكيد النقل')
            ->icon('heroicon-o-check')
            ->action(function (): void {
                $state = $this->content->getState();

                try {
                    app(GroupTransfers::class)->confirm(
                        Employee::query()->findOrFail($state['employee_id']),
                        WorkGroup::query()->findOrFail($state['work_group_id']),
                        CarbonImmutable::parse($state['effective_on']),
                        $state['reason'],
                        (bool) ($state['keep_personal_pattern'] ?? false),
                        auth()->user(),
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->title('لم يُنفَّذ النقل')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                    return;
                }

                $this->content->fill();

                Notification::make()->title('تم النقل وتسجيله')->success()->send();
            });
    }

    /** @return array{preview: array<string, mixed>|null} */
    protected function getViewData(): array
    {
        return ['preview' => $this->preview()];
    }

    /**
     * What the move would change, once the employee, the group and the date are chosen.
     *
     * @return array<string, mixed>|null
     */
    private function preview(): ?array
    {
        $state = $this->data ?? [];

        if (blank($state['employee_id'] ?? null) || blank($state['work_group_id'] ?? null) || blank($state['effective_on'] ?? null)) {
            return null;
        }

        return app(GroupTransfers::class)->preview(
            Employee::query()->findOrFail($state['employee_id']),
            WorkGroup::query()->findOrFail($state['work_group_id']),
            CarbonImmutable::parse($state['effective_on']),
            (bool) ($state['keep_personal_pattern'] ?? false),
        );
    }
}
