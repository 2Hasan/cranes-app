<?php

namespace App\Services;

/**
 * The day sheet's table: the lines of the grid, the call-sign text, and the blank lines the printed sheet keeps under
 * the people.
 */
class SheetLayout
{
    /** The printed sheet always has at least this many lines, so a short day still looks like the sheet. */
    public const MIN_LINES = 6;

    /** The code the duties sheet carries as a form. */
    public const DUTY_FORM = 'TSD/F12/V02';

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

    /**
     * The sheet as it is printed: the people of each shift, and after a blank line those away from it, with one more
     * blank line under them.
     *
     * @template T
     *
     * @param  list<list<T>>  $people  Those on each shift, in column order.
     * @param  list<list<T>>  $away  Those away from each shift.
     * @return list<list<T|null>>
     */
    public static function sheet(array $people, array $away): array
    {
        $lines = self::lines($people, 0);
        $blank = array_fill(0, max(1, count($people)), null);

        if (array_filter($away) !== []) {
            $lines = [...$lines, ...($lines === [] ? [] : [$blank]), ...self::lines($away, 0), $blank];
        }

        while (count($lines) < self::MIN_LINES) {
            $lines[] = $blank;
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
