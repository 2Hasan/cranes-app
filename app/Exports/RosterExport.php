<?php

namespace App\Exports;

use App\Services\RosterGrid;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

/** The whole period of all the groups as an Excel sheet, read from right to left with its headings kept in view. */
class RosterExport implements FromArray, ShouldAutoSize, WithEvents
{
    /** @param  array{dates: list<string>, groups: list<array<string, mixed>>}  $grid  As {@see RosterGrid::build()} gives it. */
    public function __construct(private array $grid) {}

    /** @return list<list<string|null>> */
    public function array(): array
    {
        $rows = [['المجموعة', 'الموظف', 'الرقم الوظيفي', ...$this->grid['dates']]];

        foreach ($this->grid['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $rows[] = [
                    $group['letter'],
                    $row['name'],
                    $row['number'],
                    ...array_map(fn (?array $cell): ?string => $cell['label'] ?? null, $row['cells']),
                ];
            }
        }

        return $rows;
    }

    /** @return array<class-string, callable> */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->setRightToLeft(true);
                $sheet->freezePane('D2');
                $sheet->getStyle('1:1')->getFont()->setBold(true);
            },
        ];
    }
}
