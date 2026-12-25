{{-- The bar at the bottom of a phone: the pages used every day, and the full menu. Needs: $items (label, icon, url, active). --}}
@if ($items !== [])
    <nav class="ui-nav" aria-label="التنقل السريع" x-data>
        @foreach ($items as $item)
            <a href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif>
                <x-filament::icon :icon="$item['icon']" />
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach

        <button type="button" x-on:click="$store.sidebar.open()">
            <x-filament::icon icon="heroicon-o-bars-3" />
            <span>المزيد</span>
        </button>
    </nav>
@endif
