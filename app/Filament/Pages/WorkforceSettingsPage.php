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
use Filament\Schemas\Components\Section;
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
            Section::make('الراحة والعمل المتواصل')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('rest_min_hours')
                        ->label('أقل مدة راحة بين نوبتين (ساعات)')
                        ->numeric()
                        ->minValue(0)
                        ->required(),
                    TextInput::make('max_consecutive_days')
                        ->label('أقصى عدد أيام عمل متتالية')
                        ->numeric()
                        ->minValue(1)
                        ->required(),
                ]),
            Section::make('الإجازات')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('annual_leave_days')
                        ->label('الاستحقاق السنوي من الإجازة السنوية (أيام)')
                        ->numeric()
                        ->minValue(0)
                        ->required(),
                    TextInput::make('leave_year_start')
                        ->label('بداية سنة الإجازات')
                        ->helperText('الشهر ثم اليوم، مثل 01-01 لأول يناير.')
                        ->regex('/^\d{2}-\d{2}$/')
                        ->required(),
                    TextInput::make('leave_carry_over_max_days')
                        ->label('أقصى رصيد يُرحَّل إلى السنة التالية (أيام)')
                        ->helperText('0 يعني أن الرصيد يُرحَّل كاملاً ولا يُحذف منه شيء.')
                        ->numeric()
                        ->minValue(0)
                        ->required(),
                    TextInput::make('default_concurrent_leave_limit')
                        ->label('الحد الافتراضي للإجازات المتزامنة في المجموعة')
                        ->numeric()
                        ->minValue(0)
                        ->required(),
                ]),
            Section::make('النداءات')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('call_sign_mode')
                        ->label('طريقة تدوير النداءات')
                        ->options([
                            'per_employee' => 'تدوير مستقل لكل موظف',
                            'group' => 'تدوير موحد للمجموعة',
                        ])
                        ->required(),
                    Toggle::make('call_sign_duplicate_rule')
                        ->label('منع تكرار النداء في النوبات المتزامنة')
                        ->helperText('إذا كانت النداءات أقل من موظفي النوبة يبقى الزائد بلا نداء حتى تضيف نداءات.'),
                ]),
            Section::make('المكافآت')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('reward_near_threshold_percent')
                        ->label('نسبة «قريب من المكافأة» (%)')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(100)
                        ->required(),
                ]),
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
                    app(WorkforceSettings::class)->save($this->content->getState(), 'تعديل من صفحة الإعدادات');

                    Notification::make()->title('تم حفظ الإعدادات')->success()->send();
                }),
        ];
    }
}
