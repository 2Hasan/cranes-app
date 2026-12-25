<?php

namespace App\Filament\Employee\Pages;

use App\Models\LeaveType;
use App\Services\EmployeePortal;
use App\Services\LeaveRequests;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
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

    public function getHeading(): string
    {
        return auth()->user()->employee->full_name;
    }

    public function getSubheading(): string
    {
        return 'الرقم الوظيفي '.auth()->user()->employee->employee_number;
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
                ->modalSubmitActionLabel('إرسال الطلب')
                ->icon('heroicon-o-paper-airplane')
                ->schema([
                    Select::make('leave_type_id')
                        ->label('نوع الإجازة')
                        ->options(fn (): array => LeaveType::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->live()
                        ->required(),
                    DatePicker::make('starts_on')->label('من')->native(false)->required(),
                    DatePicker::make('ends_on')
                        ->label('إلى')
                        ->native(false)
                        ->visible(fn (Get $get): bool => ! self::isHourly($get('leave_type_id')))
                        ->required(fn (Get $get): bool => ! self::isHourly($get('leave_type_id'))),
                    TextInput::make('hours')
                        ->label('عدد الساعات')
                        ->numeric()
                        ->minValue(0.5)
                        ->maxValue(24)
                        ->step(0.5)
                        ->visible(fn (Get $get): bool => self::isHourly($get('leave_type_id')))
                        ->required(fn (Get $get): bool => self::isHourly($get('leave_type_id'))),
                    Textarea::make('notes')->label('ملاحظات')->maxLength(1000),
                    FileUpload::make('attachments')
                        ->label('مستندات (مثل التقرير الطبي)')
                        ->multiple()
                        ->disk('local')
                        ->directory('leave-attachments')
                        ->visibility('private')
                        ->maxSize(5120),
                ])
                ->action(function (array $data): void {
                    $attachments = collect($data['attachments'] ?? [])
                        ->map(fn (string $path): array => ['path' => $path, 'name' => basename($path)])
                        ->values()
                        ->all();

                    try {
                        app(LeaveRequests::class)->submit(
                            auth()->user()->employee,
                            LeaveType::query()->findOrFail($data['leave_type_id']),
                            CarbonImmutable::parse($data['starts_on']),
                            CarbonImmutable::parse($data['ends_on'] ?? $data['starts_on']),
                            $data['notes'] ?? null,
                            auth()->user(),
                            $attachments,
                            isset($data['hours']) ? (float) $data['hours'] : null,
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُقدَّم الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('تم تقديم طلب الإجازة')->success()->send();
                }),
        ];
    }

    /** An hourly leave type is one measured in hours; its request has no end date. */
    private static function isHourly(mixed $leaveTypeId): bool
    {
        return $leaveTypeId !== null
            && LeaveType::query()->whereKey($leaveTypeId)->where('unit', 'hours')->exists();
    }
}
