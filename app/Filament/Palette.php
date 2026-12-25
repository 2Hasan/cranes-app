<?php

namespace App\Filament;

use Filament\Support\Colors\Color;

/** The colours both panels use, so a button or a badge looks the same to the office and to the employee. */
class Palette
{
    /**
     * The middle teals and greens are a step darker than Filament's own: white text on the plain ones is too faint to
     * read, so Filament would turn the buttons into a bright mint with dark text.
     *
     * @return array<string, array<int, string>>
     */
    public static function colors(): array
    {
        return [
            'primary' => [
                500 => 'oklch(0.545 0.101 186)',
                600 => 'oklch(0.511 0.096 186.391)',
                700 => 'oklch(0.437 0.078 188.216)',
                800 => 'oklch(0.386 0.063 188.416)',
                900 => 'oklch(0.335 0.052 188.5)',
            ] + Color::Teal,
            'success' => [
                500 => 'oklch(0.545 0.118 165)',
                600 => 'oklch(0.508 0.118 165.612)',
                700 => 'oklch(0.432 0.095 166.913)',
                800 => 'oklch(0.378 0.077 168.94)',
            ] + Color::Emerald,
            'gray' => Color::Slate,
        ];
    }
}
