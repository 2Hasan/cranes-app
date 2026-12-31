{{-- Someone on the board: the name and the call sign, or the type of leave, and under them what
     day off of theirs was cut and their note for the day. It is a button when they can be picked. Needs: $cell, $canEdit,
     $canNote, $picked and $notePicks. Takes $withGroup, true where the letter of the group is not over them already. --}}
@php($canPick = ($canEdit || $canNote) && $cell['entry_id'] !== null)
@php($isPicked = $canPick && ($canEdit ? $picked !== null && $picked['id'] === $cell['entry_id'] : in_array($cell['entry_id'], $notePicks, true)))

<{{ $canPick ? 'button' : 'div' }} @if ($canPick) type="button" data-entry="{{ $cell['entry_id'] }}" aria-pressed="{{ $isPicked ? 'true' : 'false' }}" @endif
    wire:key="person-{{ $cell['entry_id'] ?? 'leave-'.$cell['employee_id'] }}"
    @class(['ui-person', 'is-cut' => $cell['cut'] !== null, 'is-away' => in_array($cell['kind'], ['leave', 'absent'], true)])>
    <span class="ui-person-name">{{ $cell['name'] }}@if ($cell['cover']) <small>تغطية</small>@endif</span>
    @if (($withGroup ?? false) && $cell['group'] !== '')
        <span class="ui-person-group" title="المجموعة {{ $cell['group'] }}">{{ $cell['group'] }}</span>
    @endif
    @if ($cell['code'] !== '')
        <span class="ui-person-code">{{ $cell['code'] }}</span>
    @endif
    @if ($cell['cut'] !== null)
        <span class="ui-person-cut">{{ $cell['cut'] }}</span>
    @endif
    @if ($cell['note'] !== null)
        <span class="ui-person-note">{{ $cell['note'] }}</span>
    @endif
</{{ $canPick ? 'button' : 'div' }}>
