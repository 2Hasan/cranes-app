<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Section;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads an employee sheet, validates every row, and imports only when the whole file is valid.
 */
class EmployeeImporter
{
    /** Arabic column headers mapped to the logical field names. */
    private const HEADERS = [
        'الرقم الوظيفي' => 'employee_number',
        'الاسم الكامل' => 'full_name',
        'المسمى الوظيفي' => 'job_title',
        'الإدارة' => 'department',
        'القسم' => 'section',
        'نوع الدوام' => 'work_type',
        'المجموعة' => 'group',
        'الحالة' => 'status',
        'تاريخ المباشرة' => 'start_date',
        'ملاحظات' => 'notes',
    ];

    private const REQUIRED_HEADERS = ['employee_number', 'full_name'];

    private const WORK_TYPES = [
        'نوبات' => WorkType::Shift,
        'نهاري ثابت' => WorkType::Day,
        'نهار' => WorkType::Day,
    ];

    private const STATUSES = [
        'نشط' => EmployeeStatus::Active,
        'موقوف' => EmployeeStatus::Suspended,
        'منتهية خدمته' => EmployeeStatus::Left,
    ];

    public function __construct(private EmployeeService $employees) {}

    /**
     * Validates the whole file without writing anything.
     *
     * @return array{rows: list<array<string, mixed>>, errors: list<string>, created: int, updated: int}
     */
    public function preview(string $path): array
    {
        $sheets = Excel::toArray(new class implements ToArray
        {
            /** @param  array<int, array<int, mixed>>  $array */
            public function array(array $array): void {}
        }, $path);

        $sheet = $sheets[0] ?? [];
        $headerRow = array_shift($sheet) ?? [];
        $columns = $this->columnMap($headerRow);

        $errors = [];
        $missing = array_diff(self::REQUIRED_HEADERS, array_values($columns));

        if ($missing !== []) {
            return ['rows' => [], 'errors' => ['الملف لا يحتوي على أعمدة: الرقم الوظيفي والاسم الكامل.'], 'created' => 0, 'updated' => 0];
        }

        $rows = [];
        $seenNumbers = [];
        $created = 0;
        $updated = 0;

        foreach ($sheet as $index => $cells) {
            $line = $index + 2;
            $raw = $this->rawRow($cells, $columns);

            if (collect($raw)->filter()->isEmpty()) {
                continue;
            }

            $rowErrors = [];
            $number = (string) ($raw['employee_number'] ?? '');

            if ($number === '') {
                $rowErrors[] = 'الرقم الوظيفي مطلوب';
            } elseif (isset($seenNumbers[$number])) {
                $rowErrors[] = "الرقم الوظيفي {$number} مكرر في الملف";
            }

            $seenNumbers[$number] = true;

            $attributes = [
                'employee_number' => $number,
                'full_name' => (string) ($raw['full_name'] ?? ''),
            ];

            if (($raw['full_name'] ?? '') === '') {
                $rowErrors[] = 'الاسم الكامل مطلوب';
            }

            foreach (['job_title' => 'job_title', 'notes' => 'notes'] as $field => $key) {
                if (filled($raw[$key] ?? null)) {
                    $attributes[$field] = (string) $raw[$key];
                }
            }

            if (filled($raw['work_type'] ?? null)) {
                $workType = $this->lookup(self::WORK_TYPES, $raw['work_type']);

                if ($workType === null) {
                    $rowErrors[] = 'نوع الدوام غير معروف (نوبات أو نهاري ثابت)';
                } else {
                    $attributes['work_type'] = $workType;
                }
            }

            if (filled($raw['status'] ?? null)) {
                $status = $this->lookup(self::STATUSES, $raw['status']);

                if ($status === null) {
                    $rowErrors[] = 'الحالة غير معروفة (نشط، موقوف، منتهية خدمته)';
                } else {
                    $attributes['status'] = $status;
                }
            }

            $department = null;

            if (filled($raw['department'] ?? null)) {
                $department = Department::query()->where('is_active', true)->where('name', $raw['department'])->first();

                if ($department === null) {
                    $rowErrors[] = "الإدارة {$raw['department']} غير موجودة";
                } else {
                    $attributes['department_id'] = $department->getKey();
                }
            }

            if (filled($raw['section'] ?? null)) {
                $section = $department === null ? null : Section::query()
                    ->where('department_id', $department->getKey())
                    ->where('is_active', true)
                    ->where('name', $raw['section'])
                    ->first();

                if ($section === null) {
                    $rowErrors[] = "القسم {$raw['section']} غير موجود داخل الإدارة المحددة";
                } else {
                    $attributes['section_id'] = $section->getKey();
                }
            }

            if (filled($raw['start_date'] ?? null)) {
                $startDate = $this->parseDate($raw['start_date']);

                if ($startDate === null) {
                    $rowErrors[] = 'تاريخ المباشرة غير صالح (استخدم الصيغة 2026-01-31)';
                } else {
                    $attributes['start_date'] = $startDate;
                }
            }

            $group = null;

            if (filled($raw['group'] ?? null)) {
                $group = WorkGroup::query()->where('is_active', true)->where('name', $raw['group'])->first();

                if ($group === null) {
                    $rowErrors[] = "المجموعة {$raw['group']} غير موجودة أو متوقفة";
                }
            }

            $existing = $number === '' ? null : Employee::query()->where('employee_number', $number)->first();

            if ($group !== null && $existing !== null) {
                $current = $existing->groupOn(now());

                if ($current !== null && $current->getKey() !== $group->getKey()) {
                    $rowErrors[] = 'الموظف في مجموعة أخرى. النقل بين المجموعات يتم من النقل الذكي';
                }
            }

            if ($rowErrors !== []) {
                foreach ($rowErrors as $message) {
                    $errors[] = "صف {$line}: {$message}";
                }

                continue;
            }

            $existing === null ? $created++ : $updated++;

            $rows[] = [
                'action' => $existing === null ? 'create' : 'update',
                'employee_number' => $number,
                'attributes' => $attributes,
                'group_id' => $group?->getKey(),
                'group_starts_on' => $attributes['start_date'] ?? now()->toDateString(),
            ];
        }

        if ($rows === [] && $errors === []) {
            $errors[] = 'الملف لا يحتوي على أي موظف.';
        }

        return [
            'rows' => $errors === [] ? $rows : [],
            'errors' => $errors,
            'created' => $created,
            'updated' => $updated,
        ];
    }

    /**
     * Imports previewed rows in one transaction. If anything fails, nothing is saved.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int}
     */
    public function import(array $rows): array
    {
        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($rows, &$created, &$updated): void {
            foreach ($rows as $row) {
                $existing = $row['action'] === 'update'
                    ? Employee::query()->where('employee_number', $row['employee_number'])->first()
                    : null;

                $attributes = $row['attributes'];

                if ($existing === null) {
                    $attributes['work_type'] ??= WorkType::Shift;
                    $attributes['status'] ??= EmployeeStatus::Active;
                }

                $group = $row['group_id'] !== null ? WorkGroup::query()->find($row['group_id']) : null;

                $this->employees->save(
                    $attributes,
                    $existing,
                    $group,
                    CarbonImmutable::parse($row['group_starts_on']),
                    'استيراد من Excel',
                );

                $existing === null ? $created++ : $updated++;
            }
        });

        return ['created' => $created, 'updated' => $updated];
    }

    /** @param  array<int, mixed>  $headerRow  @return array<int, string> */
    private function columnMap(array $headerRow): array
    {
        $map = [];

        foreach ($headerRow as $index => $title) {
            $key = self::HEADERS[trim((string) $title)] ?? null;

            if ($key !== null) {
                $map[$index] = $key;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, mixed>  $cells
     * @param  array<int, string>  $columns
     * @return array<string, mixed>
     */
    private function rawRow(array $cells, array $columns): array
    {
        $raw = [];

        foreach ($columns as $index => $key) {
            $value = $cells[$index] ?? null;
            $raw[$key] = is_string($value) ? trim($value) : $value;
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function lookup(array $options, mixed $value): mixed
    {
        return $value === null || $value === '' ? null : ($options[trim((string) $value)] ?? null);
    }

    private function parseDate(mixed $value): ?string
    {
        if (is_numeric($value)) {
            return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->toDateString();
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', (string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
