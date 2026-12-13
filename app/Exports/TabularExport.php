<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Any report that is a heading row and plain rows, exported to Excel.
 */
class TabularExport implements FromArray, WithHeadings
{
    /**
     * @param  list<string>  $headings
     * @param  list<list<string|int|float>>  $rows
     */
    public function __construct(
        private array $headings,
        private array $rows,
    ) {}

    /** @return list<string> */
    public function headings(): array
    {
        return $this->headings;
    }

    /** @return list<list<string|int|float>> */
    public function array(): array
    {
        return $this->rows;
    }
}
