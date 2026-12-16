<?php

namespace App\Exports;

use App\Models\RosterVersion;
use App\Services\RosterGrid;
use Maatwebsite\Excel\Concerns\FromArray;

class RosterExport implements FromArray
{
    /** @param  array<string, list<int>>|null  $shownVersions  Version ids by date, to export every group's roster. */
    public function __construct(
        private RosterVersion $version,
        private RosterGrid $grid,
        private ?array $shownVersions = null,
    ) {}

    /**
     * @return list<list<string|null>>
     */
    public function array(): array
    {
        $grid = $this->grid->build($this->version, $this->shownVersions);
        $manyGroups = count(array_unique(array_column($grid['rows'], 'group'))) > 1;

        $header = [...($manyGroups ? ['المجموعة'] : []), 'الموظف', 'الرقم الوظيفي', ...$grid['dates']];

        $rows = array_map(
            fn (array $row): array => [...($manyGroups ? [$row['group']] : []), $row['name'], $row['number'], ...$row['cells']],
            $grid['rows'],
        );

        return [$header, ...$rows];
    }
}
