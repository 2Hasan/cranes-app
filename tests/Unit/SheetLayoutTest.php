<?php

namespace Tests\Unit;

use App\Services\SheetLayout;
use PHPUnit\Framework\TestCase;

class SheetLayoutTest extends TestCase
{
    public function test_an_empty_day_still_has_the_minimum_blank_lines(): void
    {
        $lines = SheetLayout::lines([[], [], []]);

        $this->assertCount(SheetLayout::MIN_LINES, $lines);
        $this->assertSame([null, null, null], $lines[0]);
    }

    public function test_the_minimum_number_of_lines_can_be_lower(): void
    {
        $this->assertSame([['A', null]], SheetLayout::lines([['A'], []], 1));
        $this->assertSame([[null, null]], SheetLayout::lines([[], []], 1));
    }

    public function test_more_people_than_the_minimum_add_lines(): void
    {
        $lines = SheetLayout::lines([array_fill(0, 8, 'X'), [], []]);

        $this->assertCount(8, $lines);
    }

    public function test_a_call_sign_prints_with_a_space_between_letter_and_number(): void
    {
        $this->assertSame('—', SheetLayout::callSignLabel(null));
        $this->assertSame('—', SheetLayout::callSignLabel(''));
        $this->assertSame('س 1', SheetLayout::callSignLabel('س1'));
        $this->assertSame('ش 10', SheetLayout::callSignLabel('ش10'));
        $this->assertSame('ABC', SheetLayout::callSignLabel('ABC'));
    }
}
