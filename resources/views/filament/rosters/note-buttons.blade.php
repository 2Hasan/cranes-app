{{-- Writing or removing the note of those picked. Needs: $notePicked, as notePicked() gives it. Takes $main, true when
     it is what the panel is for. --}}
<button type="button" @class(['ui-target', 'is-main' => $main ?? false]) wire:click="openNote('writeNote')">{{ $notePicked['has_note'] ? 'تعديل الملاحظة' : 'كتابة مهمة أو ملاحظة' }}</button>
@if ($notePicked['has_note'])
    <button type="button" class="ui-target" wire:click="openNote('removeNote')">حذف الملاحظة</button>
@endif
