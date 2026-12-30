<?php

namespace App\Filament\Exports;

use App\Models\Employee;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class EmployeeExporter extends Exporter
{
    protected static ?string $model = Employee::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('employee_number')->label('الرقم الوظيفي'),
            ExportColumn::make('full_name')->label('الاسم الكامل'),
            ExportColumn::make('job_title')->label('المسمى الوظيفي'),
            ExportColumn::make('phone')->label('رقم الهاتف'),
            ExportColumn::make('system_username')->label('اسم المستخدم'),
            ExportColumn::make('department.name')->label('الإدارة'),
            ExportColumn::make('section.name')->label('القسم'),
            ExportColumn::make('work_type')
                ->label('نوع الدوام')
                ->formatStateUsing(fn ($state): ?string => $state?->getLabel()),
            ExportColumn::make('status')
                ->label('الحالة')
                ->formatStateUsing(fn ($state): ?string => $state?->getLabel()),
            ExportColumn::make('start_date')->label('تاريخ المباشرة'),
            ExportColumn::make('notes')->label('ملاحظات'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'تم تصدير '.number_format($export->successful_rows).' موظف.';
    }
}
