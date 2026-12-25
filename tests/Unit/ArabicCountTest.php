<?php

namespace Tests\Unit;

use App\Services\ArabicCount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ArabicCountTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function counts(): array
    {
        return [
            'no days' => [ArabicCount::days(0), '0 يوم'],
            'one day' => [ArabicCount::days(1), 'يوم واحد'],
            'two days' => [ArabicCount::days(2), 'يومان'],
            'two days after a preposition' => [ArabicCount::days(2, afterPreposition: true), 'يومين'],
            'a few days' => [ArabicCount::days(10), '10 أيام'],
            'many days' => [ArabicCount::days(80), '80 يوماً'],
            'past a hundred' => [ArabicCount::days(103), '103 أيام'],
            'a round hundred' => [ArabicCount::days(200), '200 يوم'],
            'one hour' => [ArabicCount::hours(1), 'ساعة واحدة'],
            'two hours' => [ArabicCount::hours(2), 'ساعتان'],
            'a few hours' => [ArabicCount::hours(8.0), '8 ساعات'],
            'many hours' => [ArabicCount::hours(16), '16 ساعة'],
            'part of an hour' => [ArabicCount::hours(2.5), '2.5 ساعة'],
        ];
    }

    #[DataProvider('counts')]
    public function test_the_counted_word_follows_its_number(string $count, string $expected): void
    {
        $this->assertSame($expected, $count);
    }
}
