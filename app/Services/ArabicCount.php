<?php

namespace App\Services;

/**
 * A number with its counted word, as Arabic writes it: «يومان», «3 أيام», «80 يوماً», «200 يوم».
 */
class ArabicCount
{
    /** @param  bool  $afterPreposition  After «بعد», «كل» or «منذ» the pair is «يومين». */
    public static function days(int $days, bool $afterPreposition = false): string
    {
        return match (true) {
            $days === 1 => 'يوم واحد',
            $days === 2 => $afterPreposition ? 'يومين' : 'يومان',
            self::isFew($days) => $days.' أيام',
            $days % 100 >= 11 => $days.' يوماً',
            default => $days.' يوم',
        };
    }

    public static function hours(float $hours): string
    {
        $number = rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');

        return match (true) {
            $hours === 1.0 => 'ساعة واحدة',
            $hours === 2.0 => 'ساعتان',
            floor($hours) === $hours && self::isFew((int) $hours) => $number.' ساعات',
            default => $number.' ساعة',
        };
    }

    /** After «في» or another preposition: «نوبة واحدة», «نوبتين», «3 نوبات», «20 نوبة». */
    public static function shifts(int $shifts): string
    {
        return match (true) {
            $shifts === 1 => 'نوبة واحدة',
            $shifts === 2 => 'نوبتين',
            self::isFew($shifts) => $shifts.' نوبات',
            default => $shifts.' نوبة',
        };
    }

    /** Three to ten, on its own or past a hundred: the counted word is plural. */
    private static function isFew(int $count): bool
    {
        return $count % 100 >= 3 && $count % 100 <= 10;
    }
}
