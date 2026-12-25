{{-- The switch between the ways to show a schedule. Needs: $model (the property it sets), $current and $modes (label by value). --}}
<div class="ui-seg" role="group" aria-label="طريقة العرض">
    @foreach ($modes as $value => $label)
        <button type="button" wire:click="$set('{{ $model }}', '{{ $value }}')" aria-pressed="{{ $current === $value ? 'true' : 'false' }}">{{ $label }}</button>
    @endforeach
</div>
