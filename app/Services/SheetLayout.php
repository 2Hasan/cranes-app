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
     * Lays the cells out as table lines, one column for each list. Missing cells on a line are null.
     *
     * @template T
     *
     * @param  list<list<T>>  $columns  One list of cells per column, in column order.
     * @return list<list<T|null>>
     */
    public static function lines(array $columns, int $minLines = self::MIN_LINES): array
    {
        if ($columns === []) {
            $columns = [[]];
        }

        $lineCount = max([$minLines, ...array_map('count', $columns)]);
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
