<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Exports\EmployeeExporter;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Schemas\EmployeeForm;
use App\Models\Employee;
use App\Services\EmployeeImporter;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ManageEmployees extends ManageRecords
{
    protected static string $resource = EmployeeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('إضافة موظف')
                ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                ->using(fn (CreateAction $action, array $data): Employee => EmployeeForm::add($action, fn (): Employee => EmployeeForm::save(null, $data))),
            Action::make('previewImport')
                ->label('معاينة استيراد Excel')
                ->modalSubmitActionLabel('معاينة')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                ->schema([
                    FileUpload::make('file')
                        ->label('ملف Excel')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'text/csv',
                        ])
                        ->disk('local')
                        ->directory('employee-imports')
                        ->visibility('private')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $preview = app(EmployeeImporter::class)->preview(Storage::disk('local')->path($data['file']));

                    if ($preview['errors'] !== []) {
                        cache()->forget($this->importCacheKey());

                        Notification::make()
                            ->title('لم يُستورد أي موظف، الملف فيه أخطاء')
                            ->body(implode("\n", array_slice($preview['errors'], 0, 10)))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    cache()->put($this->importCacheKey(), $preview['rows'], now()->addMinutes(30));

                    Notification::make()
                        ->title("المعاينة جاهزة: إضافة {$preview['created']} وتحديث {$preview['updated']}")
                        ->body(($preview['returning'] === [] ? '' : 'محذوفون يعودون بسجلهم السابق: '.implode('، ', $preview['returning']).'. ')
                            .'اضغط "تأكيد الاستيراد" لتنفيذه. تبقى المعاينة 30 دقيقة.')
                        ->success()
                        ->send();
                }),
            Action::make('confirmImport')
                ->label('تأكيد الاستيراد')
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn (): bool => cache()->has($this->importCacheKey()))
                ->requiresConfirmation()
                ->action(function (): void {
                    $rows = cache()->pull($this->importCacheKey());

                    if (! is_array($rows)) {
                        Notification::make()->title('لا توجد معاينة نشطة')->warning()->send();

                        return;
                    }

                    try {
                        $result = app(EmployeeImporter::class)->import($rows);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('لم يُستورد أي موظف')
                            ->body(collect($exception->errors())->flatten()->implode("\n"))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title("تم الاستيراد: إضافة {$result['created']} وتحديث {$result['updated']}")
                        ->success()
                        ->send();
                }),
            ExportAction::make()
                ->label('تصدير Excel')
                ->exporter(EmployeeExporter::class)
                ->visible(fn (): bool => auth()->user()?->can('employees.view') ?? false),
        ];
    }

    private function importCacheKey(): string
    {
        return 'employee-import:'.auth()->id();
    }
}
