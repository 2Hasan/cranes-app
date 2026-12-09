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

    /** @var array<string, mixed>|null */
    public ?array $data = [];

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
                ->required(),
            Select::make('work_group_id')
                ->label('المجموعة الجديدة')
                ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->required(),
            DatePicker::make('effective_on')
                ->label('يسري من تاريخ')
                ->native(false)
                ->required(),
            Toggle::make('keep_personal_pattern')
                ->label('الاحتفاظ بالنمط الخاص للموظف'),
            Textarea::make('reason')
                ->label('سبب النقل')
                ->required()
                ->maxLength(500),
        ])->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('معاينة')
                ->color('gray')
                ->action(function (): void {
                    $preview = $this->previewFromForm();

                    if ($preview === null) {
                        return;
                    }

                    $lines = [
                        'من: '.($preview['from'] ?? 'غير معيّن').' إلى: '.$preview['to'],
                        'آخر نوبة عمل: '.($preview['last_worked'] ?? '—'),
                        'النوبة القادمة في المجموعة القديمة: '.($preview['next_in_old_group'] ?? '—'),
                        'أول نوبة في المجموعة الجديدة: '.($preview['first_in_new_group'] ?? '—'),
                        'الراحة بينهما: '.($preview['rest_hours'] !== null ? $preview['rest_hours'].' ساعة' : '—'),
                        'تعارضات مع الجدول المعتمد للمجموعة الجديدة: '.$preview['conflicts'],
                        'النمط الجديد: '.($preview['new_pattern'] ?? 'لا يوجد نمط بعد'),
                    ];

                    foreach ($preview['findings'] as $finding) {
                        $lines[] = ($finding['severity'] === 'block' ? 'منع: ' : 'تحذير: ').$finding['message'];
                    }

                    $blocked = collect($preview['findings'])->contains(fn (array $finding): bool => $finding['severity'] === 'block');

                    Notification::make()
                        ->title($blocked ? 'لا يمكن النقل بهذا التاريخ' : 'المعاينة جاهزة')
                        ->body(implode("\n", $lines))
                        ->color($blocked ? 'danger' : 'success')
                        ->persistent()
                        ->send();
                }),
            Action::make('confirm')
                ->label('تأكيد النقل')
                ->color('success')
                ->requiresConfirmation()
                ->action(function (): void {
                    $state = $this->data ?? [];

                    try {
                        app(GroupTransfers::class)->confirm(
                            Employee::query()->findOrFail($state['employee_id'] ?? 0),
                            WorkGroup::query()->findOrFail($state['work_group_id'] ?? 0),
                            CarbonImmutable::parse($state['effective_on'] ?? now()),
                            (string) ($state['reason'] ?? ''),
                            (bool) ($state['keep_personal_pattern'] ?? false),
                            auth()->user(),
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُنفَّذ النقل')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    $this->data = [];

                    Notification::make()->title('تم النقل وتسجيله')->success()->send();
                }),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function previewFromForm(): ?array
    {
        $state = $this->data ?? [];

        if (blank($state['employee_id'] ?? null) || blank($state['work_group_id'] ?? null) || blank($state['effective_on'] ?? null)) {
            Notification::make()->title('أكمل الموظف والمجموعة وتاريخ السريان')->warning()->send();

            return null;
        }

        return app(GroupTransfers::class)->preview(
            Employee::query()->findOrFail($state['employee_id']),
            WorkGroup::query()->findOrFail($state['work_group_id']),
            CarbonImmutable::parse($state['effective_on']),
        );
    }
}
