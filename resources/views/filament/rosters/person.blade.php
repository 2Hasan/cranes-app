{{-- Someone on the board: the name and the call sign, or the type of leave. It is a button when they can be picked.
     Needs: $cell, $canEdit and $picked. --}}
@php($canPick = $canEdit && $cell['entry_id'] !== null)
@php($isPicked = $canPick && $picked !== null && $picked['id'] === $cell['entry_id'])

<{{ $canPick ? 'button' : 'div' }} @if ($canPick) type="button" data-entry="{{ $cell['entry_id'] }}" aria-pressed="{{ $isPicked ? 'true' : 'false' }}" @endif
    wire:key="person-{{ $cell['entry_id'] ?? 'leave-'.$cell['employee_id'] }}"
    @class(['ui-person', 'is-away' => in_array($cell['kind'], ['leave', 'absent'], true)])>
    <span class="ui-person-name">{{ $cell['name'] }}@if ($cell['cover']) <small>تغطية</small>@endif</span>
    @if ($cell['code'] !== '')
        <span class="ui-person-code">{{ $cell['code'] }}</span>
    @endif
</{{ $canPick ? 'button' : 'div' }}>
