<?php

namespace App\Filament\Employee\Pages;

use App\Models\LeaveType;
use App\Services\EmployeePortal;
use App\Services\LeaveRequests;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

/**
 * The employee's own page: next shifts, leave balances and requests, points and rewards.
 */
class MyDashboard extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUser;

    protected static ?string $navigationLabel = 'بياناتي';

    protected static ?string $title = 'بياناتي';

    protected string $view = 'filament.employee.dashboard';

    public static function canAccess(): bool
    {
        return auth()->user()?->employee()->exists() ?? false;
    }

    /**
     * The data for the view. Only the signed-in employee's own rows are read.
     *
     * @return array<string, mixed>
     */
    public function portalSummary(): array
    {
        return app(EmployeePortal::class)->summary(auth()->user()->employee, CarbonImmutable::today());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestLeave')
                ->label('طلب إجازة')
                ->icon('heroicon-o-paper-airplane')
                ->schema([
                    Select::make('leave_type_id')
                        ->label('نوع الإجازة')
                        ->options(fn (): array => LeaveType::query()->where('is_active', true)->pluck('name', 'id')->all())
                        ->required(),
                    DatePicker::make('starts_on')->label('من')->native(false)->required(),
                    DatePicker::make('ends_on')->label('إلى')->native(false)->required(),
                    Textarea::make('notes')->label('ملاحظات')->maxLength(1000),
                ])
                ->action(function (array $data): void {
                    try {
                        app(LeaveRequests::class)->submit(
                            auth()->user()->employee,
                            LeaveType::query()->findOrFail($data['leave_type_id']),
                            CarbonImmutable::parse($data['starts_on']),
                            CarbonImmutable::parse($data['ends_on']),
                            $data['notes'] ?? null,
                            auth()->user(),
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُقدَّم الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('تم تقديم طلب الإجازة')->success()->send();
                }),
        ];
    }
}
