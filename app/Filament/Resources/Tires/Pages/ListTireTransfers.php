<?php

namespace App\Filament\Resources\Tires\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\TireDamages\TireDamageResource;
use App\Filament\Resources\TireIntakes\TireIntakeResource;
use App\Filament\Resources\TireOwnerReturns\TireOwnerReturnResource;
use App\Filament\Resources\TireReturns\TireReturnResource;
use App\Filament\Resources\Tires\TireTransferResource;
use App\Filament\Widgets\TireBalanceOverview;
use App\Models\Employee;
use App\Models\TireReturn;
use App\Models\TireTransfer;
use App\Services\TireStock;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListTireTransfers extends ListRecords
{
    protected static string $resource = TireTransferResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            TireBalanceOverview::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('transfer')
                ->label('نقل مطاط')
                ->modalSubmitActionLabel('نقل')
                ->visible(fn (): bool => auth()->user()?->can('tires.transfer') ?? false)
                ->icon('heroicon-o-arrow-right-circle')
                ->schema([
                    self::siteNameField('from_site_name', 'من موقع'),
                    self::ownerNameField(),
                    self::siteNameField('to_site_name', 'إلى موقع'),
                    Textarea::make('to_site_details')
                        ->label('تفاصيل الموقع الجديد (اختياري)')
                        ->maxLength(1000),
                    TextInput::make('quantity')
                        ->label('العدد')
                        ->numeric()
                        ->minValue(1)
                        ->required(),
                    self::handledByField(),
                    DateTimePicker::make('moved_at')
                        ->label('التاريخ والوقت')
                        ->default(now())
                        ->seconds(false)
                        ->required(),
                    Textarea::make('note')
                        ->label('ملاحظة')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    self::runStockChange(function () use ($data): void {
                        $stock = app(TireStock::class);

                        $stock->transfer(
                            $stock->siteByName($data['from_site_name']),
                            $stock->siteByName($data['to_site_name'], $data['to_site_details'] ?? null),
                            $stock->ownerByName($data['owner_name']),
                            (int) $data['quantity'],
                            Employee::query()->findMany($data['employee_ids']),
                            Carbon::parse($data['moved_at']),
                            $data['note'] ?? null,
                            auth()->user(),
                        );
                    });
                })
                ->successNotificationTitle('تم تسجيل النقل'),
            Action::make('intake')
                ->label('إضافة مطاط لموقع')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('tires.intake') ?? false)
                ->icon('heroicon-o-plus')
                ->schema([
                    self::siteNameField('site_name', 'الموقع'),
                    self::ownerNameField(),
                    TextInput::make('quantity')
                        ->label('العدد')
                        ->numeric()
                        ->minValue(1)
                        ->required(),
                    DatePicker::make('received_on')
                        ->label('التاريخ')
                        ->default(now())
                        ->required(),
                    TextInput::make('note')
                        ->label('ملاحظة')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    self::runStockChange(function () use ($data): void {
                        $stock = app(TireStock::class);

                        $stock->addIntake(
                            $stock->siteByName($data['site_name']),
                            $stock->ownerByName($data['owner_name']),
                            (int) $data['quantity'],
                            Carbon::parse($data['received_on']),
                            $data['note'] ?? null,
                            auth()->user(),
                        );
                    });
                })
                ->successNotificationTitle('تمت إضافة المطاط'),
            Action::make('damage')
                ->label('تسجيل تالف')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('tires.damage') ?? false)
                ->icon('heroicon-o-exclamation-triangle')
                ->schema([
                    self::siteNameField('site_name', 'الموقع'),
                    self::ownerNameField(),
                    TextInput::make('quantity')
                        ->label('عدد التالف')
                        ->numeric()
                        ->minValue(1)
                        ->required(),
                    DatePicker::make('recorded_on')
                        ->label('التاريخ')
                        ->default(now())
                        ->required(),
                    TextInput::make('note')
                        ->label('ملاحظة')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    self::runStockChange(function () use ($data): void {
                        $stock = app(TireStock::class);

                        $stock->recordDamage(
                            $stock->siteByName($data['site_name']),
                            $stock->ownerByName($data['owner_name']),
                            (int) $data['quantity'],
                            Carbon::parse($data['recorded_on']),
                            $data['note'] ?? null,
                            auth()->user(),
                        );
                    });
                })
                ->successNotificationTitle('تم تسجيل التالف'),
            Action::make('returnToOwner')
                ->label('رجوع مطاط للمالك')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('tires.owner_return') ?? false)
                ->icon('heroicon-o-arrow-uturn-left')
                ->schema([
                    self::siteNameField('site_name', 'من الموقع'),
                    self::ownerNameField(),
                    TextInput::make('quantity')
                        ->label('العدد')
                        ->numeric()
                        ->minValue(1)
                        ->required(),
                    DateTimePicker::make('returned_at')
                        ->label('التاريخ والوقت')
                        ->default(now())
                        ->seconds(false)
                        ->required(),
                    TextInput::make('note')
                        ->label('ملاحظة')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    self::runStockChange(function () use ($data): void {
                        $stock = app(TireStock::class);

                        $stock->returnToOwner(
                            $stock->siteByName($data['site_name']),
                            $stock->ownerByName($data['owner_name']),
                            (int) $data['quantity'],
                            Carbon::parse($data['returned_at']),
                            $data['note'] ?? null,
                            auth()->user(),
                        );
                    });
                })
                ->successNotificationTitle('تم تسجيل الرجوع للمالك'),
            Action::make('report')
                ->label('تقرير PDF')
                ->visible(fn (): bool => auth()->user()?->can('tires.report') ?? false)
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->url(fn (): string => route('tires.report'), shouldOpenInNewTab: true),
            ActionGroup::make([
                Action::make('intakeRecords')
                    ->label('سجل الإضافات')
                    ->icon('heroicon-o-plus-circle')
                    ->url(TireIntakeResource::getUrl()),
                Action::make('damageRecords')
                    ->label('سجل التالف')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->url(TireDamageResource::getUrl()),
                Action::make('ownerReturnRecords')
                    ->label('سجل الرجوع للمالك')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->url(TireOwnerReturnResource::getUrl()),
                Action::make('returnRecords')
                    ->label('سجل الاسترجاعات')
                    ->icon('heroicon-o-arrow-path')
                    ->url(TireReturnResource::getUrl()),
            ])
                ->label('السجلات والتعديل')
                ->visible(fn (): bool => auth()->user()?->can('tires.logs') ?? false)
                ->icon('heroicon-o-queue-list')
                ->button()
                ->color('gray'),
        ];
    }

    /**
     * Runs a stock change. A refused change (for example one that would leave a negative count)
     * is shown to the user as a notification instead of failing silently.
     *
     * @param  callable(): void  $change
     *
     * @throws Halt
     */
    public static function runStockChange(callable $change): void
    {
        try {
            $change();
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('لم يتم التنفيذ')
                ->body(collect($exception->errors())->flatten()->first())
                ->danger()
                ->persistent()
                ->send();

            throw new Halt;
        }
    }

    /** Who took the tires to another site. */
    public static function handledByField(?TireTransfer $transfer = null): Select
    {
        return self::employeesField('من أخذها', 'النقل', $transfer?->employees, $transfer?->handled_by);
    }

    /** Who brought the tires back. */
    public static function returnedByField(?TireReturn $return = null): Select
    {
        return self::employeesField('من رجعها', 'الاسترجاع', $return?->employees, $return?->returned_by);
    }

    /**
     * One or several of the active employees. A transfer or return recorded with a typed name shows it, and keeps it
     * until employees are chosen.
     *
     * @param  ?Collection<int, Employee>  $current  Those on the record being edited.
     */
    private static function employeesField(string $label, string $movement, ?Collection $current, ?string $names): Select
    {
        $chosen = $current?->modelKeys() ?? [];
        $typedOnly = $current !== null && $chosen === [];

        return Select::make('employee_ids')
            ->label($label)
            ->multiple()
            ->options(fn (): array => Employee::withTrashed()
                ->where(fn ($active) => $active->whereNull('deleted_at')->where('status', EmployeeStatus::Active))
                ->orWhereKey($chosen)
                ->orderBy('full_name')
                ->pluck('full_name', 'id')
                ->all())
            ->searchable()
            ->required(! $typedOnly)
            ->helperText($typedOnly
                ? "الاسم المكتوب عند التسجيل: {$names}. اختر الموظفين ليُحسب {$movement} في نقاطهم."
                : "اختر موظفاً أو أكثر. يُحسب {$movement} في نقاط كل واحد منهم.");
    }

    public static function siteNameField(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->maxLength(255)
            ->required();
    }

    public static function ownerNameField(): TextInput
    {
        return TextInput::make('owner_name')
            ->label('المالك')
            ->maxLength(120)
            ->required();
    }
}
