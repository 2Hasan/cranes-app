<?php

namespace App\Services;

/**
 * The day sheet's table, shared by the daily sheet and the roster's day view: the lines of the grid, the call-sign text,
 * and the blank lines the printed sheet keeps under the people.
 */
class SheetLayout
{
    /** The printed sheet always has at least this many lines, so a short day still looks like the sheet. */
    public const MIN_LINES = 6;

    /**
     * Lays the cells out as table lines. Each shift is one column. Leaves go under the first shift, after one blank line
     * when that shift has people. Missing cells on a line are null.
     *
     * @template T
     *
     * @param  list<list<T>>  $columns  One list of cells per shift, in shift order.
     * @param  list<T>  $leaves  Leaves and absences, listed under the first shift.
     * @return list<list<T|null>>
     */
    public static function lines(array $columns, array $leaves): array
    {
        if ($columns === []) {
            $columns = [[]];
        }

        if ($leaves !== []) {
            if ($columns[0] !== []) {
                $columns[0][] = null;
            }

            foreach ($leaves as $leave) {
                $columns[0][] = $leave;
            }
        }

        $lineCount = max([self::MIN_LINES, ...array_map('count', $columns)]);
        $lines = [];

        for ($line = 0; $line < $lineCount; $line++) {
            $lines[] = array_map(fn (array $column): mixed => $column[$line] ?? null, $columns);
        }

        return $lines;
    }

    /** A call sign as the sheet prints it: the letter, a space, then the number (س1 prints as س 1). */
    public static function callSignLabel(?string $code): string
    {
        if ($code === null || $code === '') {
            return '—';
        }

        return preg_replace('/^(\p{L}+)(\d+)$/u', '$1 $2', $code) ?? $code;
    }
}
