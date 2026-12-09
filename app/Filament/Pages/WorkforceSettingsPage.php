<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Services\WorkforceSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class WorkforceSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::System;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'إعدادات الموارد';

    protected static ?string $title = 'إعدادات الموارد';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('settings.manage') ?? false;
    }

    public function mount(WorkforceSettings $settings): void
    {
        $this->data = $settings->all();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('rest_min_hours')
                ->label('أقل مدة راحة بين شفتين (ساعات)')
                ->numeric()
                ->minValue(0)
                ->required(),
            TextInput::make('max_consecutive_days')
                ->label('أقصى عدد أيام عمل متتالية')
                ->numeric()
                ->minValue(1)
                ->required(),
            TextInput::make('annual_leave_days')
                ->label('الاستحقاق السنوي من الإجازة السنوية (أيام)')
                ->numeric()
                ->minValue(0)
                ->required(),
            TextInput::make('leave_year_start')
                ->label('بداية السنة الإجازية (MM-DD)')
                ->regex('/^\d{2}-\d{2}$/')
                ->required(),
            TextInput::make('leave_carry_over_cap_days')
                ->label('أقصى رصيد يُرحَّل إلى السنة التالية (أيام)')
                ->numeric()
                ->minValue(0)
                ->required(),
            TextInput::make('default_concurrent_leave_limit')
                ->label('الحد الافتراضي للإجازات المتزامنة في المجموعة')
                ->numeric()
                ->minValue(0)
                ->required(),
            TextInput::make('reward_near_threshold_percent')
                ->label('نسبة "قريب من المكافأة" (%)')
                ->numeric()
                ->minValue(1)
                ->maxValue(100)
                ->required(),
            TextInput::make('share_sheet_supervisor_label')
                ->label('تسمية مشرف النوبة في جدول المشاركة')
                ->maxLength(60)
                ->required(),
            Select::make('call_sign_mode')
                ->label('طريقة تدوير النداءات')
                ->options([
                    'per_employee' => 'تدوير مستقل لكل موظف',
                    'group' => 'تدوير موحد للمجموعة',
                ])
                ->required(),
            Toggle::make('call_sign_duplicate_rule')
                ->label('منع تكرار النداء في الشفتات المتزامنة'),
        ])->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('حفظ الإعدادات')
                ->icon('heroicon-o-check')
                ->visible(fn (): bool => auth()->user()?->can('settings.manage') ?? false)
                ->action(function (): void {
                    app(WorkforceSettings::class)->save($this->data ?? [], 'تعديل من صفحة الإعدادات');

                    Notification::make()->title('تم حفظ الإعدادات')->success()->send();
                }),
        ];
    }
}
