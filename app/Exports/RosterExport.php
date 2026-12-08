<?php

namespace App\Exports;

use App\Models\RosterVersion;
use App\Services\RosterGrid;
use Maatwebsite\Excel\Concerns\FromArray;

class RosterExport implements FromArray
{
    public function __construct(
        private RosterVersion $version,
        private RosterGrid $grid,
    ) {}

    /**
     * @return list<list<string|null>>
     */
    public function array(): array
    {
        $grid = $this->grid->build($this->version);

        $header = ['الموظف', 'الرقم الوظيفي', ...$grid['dates']];

        $rows = array_map(
            fn (array $row): array => [$row['name'], $row['number'], ...$row['cells']],
            $grid['rows'],
        );

        return [$header, ...$rows];
    }
}
