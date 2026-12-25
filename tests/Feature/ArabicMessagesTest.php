<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArabicMessagesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function messageFiles(): array
    {
        return ['validation' => ['validation'], 'auth' => ['auth'], 'passwords' => ['passwords'], 'pagination' => ['pagination']];
    }

    #[DataProvider('messageFiles')]
    public function test_every_message_of_the_framework_is_in_arabic(string $file): void
    {
        $english = Arr::dot(Arr::except(trans($file, [], 'en'), ['custom', 'attributes']));

        foreach (array_keys($english) as $key) {
            $this->assertTrue(trans()->hasForLocale("{$file}.{$key}", 'ar'), "{$file}.{$key} has no Arabic text.");
        }
    }

    public function test_an_empty_field_and_a_long_one_are_named_in_arabic(): void
    {
        $errors = Validator::make(['note' => str_repeat('أ', 6)], ['name' => 'required', 'note' => 'max:5'], attributes: ['name' => 'الاسم', 'note' => 'ملاحظة'])->errors();

        $this->assertSame('حقل «الاسم» مطلوب.', $errors->first('name'));
        $this->assertSame('يجب ألا يزيد عدد حروف «ملاحظة» على 5.', $errors->first('note'));
    }

    public function test_the_words_filament_has_only_in_english_are_in_arabic(): void
    {
        $this->assertSame('(مطلوب)', __('filament::components/required-mark.label'));
        $this->assertSame('اختر من القائمة.', __('filament-forms::components.select.required_description'));
        $this->assertSame('تحريك الاسم إلى الأعلى', __('filament-tables::table.column_manager.actions.move_up.label', ['column' => 'الاسم']));
    }

    public function test_a_dialog_is_saved_with_a_button_that_says_so(): void
    {
        $this->assertSame('حفظ', __('filament-actions::modal.actions.submit.label'));
        $this->assertSame('إلغاء', __('filament-actions::modal.actions.cancel.label'));
    }
}
