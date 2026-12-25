{{-- Who will not be found on the roster, and what puts them on it. Needs: $missing (late, groups, elsewhere,
     ungrouped). --}}
@if ($missing['late'] !== [])
    <div class="ui-note">
        <p><b>ينضمون بعد بداية الجدول:</b> {{ implode('، ', $missing['late']) }}. لا تظهر أسماؤهم قبل هذه التواريخ.</p>
        {{ $this->bringForwardAction }}
    </div>
@endif

@if ($missing['groups'] !== [])
    <div class="ui-note">
        <p><b>ليست في الجدول:</b> {{ implode('، ', $missing['groups']) }}. لإضافتها اضغط «المزيد» ثم «تحديث الأسماء».</p>
    </div>
@endif

@if ($missing['elsewhere'] !== [])
    <div class="ui-note">
        <div>
            <p><b>من جدول آخر لم يُعتمد:</b> اعتماد هذا الجدول لا يشمل هذه المجموعات، ويُعتمد جدولها من صفحته.</p>
            <ul>
                @foreach ($missing['elsewhere'] as $other)
                    <li>{{ $other['group'] }}: <x-filament::link :href="$other['url']">جدول {{ $other['period'] }}</x-filament::link></li>
                @endforeach
            </ul>
        </div>
    </div>
@endif

@if ($missing['ungrouped'] > 0)
    <div class="ui-note">
        <p><b>موظفو نوبات بلا مجموعة:</b> {{ $missing['ungrouped'] }}. لا يظهرون في الجدول حتى تضيفهم إلى مجموعة.</p>
        @if ($this->groupsUrl() !== null)
            <x-filament::link :href="$this->groupsUrl()">فتح المجموعات</x-filament::link>
        @endif
    </div>
@endif
