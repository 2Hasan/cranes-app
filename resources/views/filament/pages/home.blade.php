<x-filament-panels::page>
    <div class="ui-home">
        @if ($today !== null)
            <section class="ui-panel ui-home-day">
                <h2 class="ui-heading">نوبات {{ $today['weekday'] }} <span class="ui-muted">{{ $today['label'] }}</span></h2>

                @include('filament.pages.shift-band', ['today' => $today])
            </section>
        @endif

        <section class="ui-panel">
            <h2 class="ui-heading">يحتاج قرارك الآن</h2>

            @forelse ($waiting as $row)
                <a class="ui-row" href="{{ $row['url'] }}">
                    <span class="ui-wait {{ $row['urgent'] ? 'is-urgent' : '' }}">{{ $row['count'] ?? '!' }}</span>
                    <span class="ui-row-name">{{ $row['label'] }}</span>
                    <x-filament::icon icon="heroicon-m-chevron-left" class="ui-row-go" />
                </a>
            @empty
                <p class="ui-empty">لا يوجد ما ينتظر قرارك.</p>
            @endforelse
        </section>

        @if ($today !== null)
            <section class="ui-panel">
                <h2 class="ui-heading">في إجازة اليوم <span class="ui-muted">{{ count($today['away']) }}</span></h2>

                @forelse ($today['away'] as $row)
                    <div class="ui-row">
                        <span class="ui-row-name">{{ $row['name'] }}</span>
                        <span class="ui-chip kind-leave">{{ $row['type'] }}</span>
                        <span class="ui-row-end ui-muted">إلى {{ $row['until'] }}</span>
                    </div>
                @empty
                    <p class="ui-empty">لا أحد في إجازة اليوم.</p>
                @endforelse
            </section>

            <section class="ui-panel">
                <h2 class="ui-heading">الموظفون والنوبات</h2>

                <dl class="ui-figures">
                    <div><dt>الموظفون</dt><dd>{{ $people['active'] }}</dd></div>
                    <div><dt>موظفو النوبات</dt><dd>{{ $people['shift'] }}</dd></div>
                    <div><dt>موظفو النهار</dt><dd>{{ $people['day'] }}</dd></div>
                    <div><dt>أيام العمل الإضافي هذا الشهر</dt><dd>{{ $people['overtime_days'] }}</dd></div>
                </dl>
            </section>
        @endif

        @if ($cranes !== null)
            <section class="ui-panel">
                <h2 class="ui-heading">حالة الرافعات</h2>

                <dl class="ui-figures">
                    <div><dt>إجمالي الرافعات</dt><dd>{{ $cranes['total'] }}</dd></div>
                    <div><dt>تعمل</dt><dd>{{ $cranes['working'] }}</dd></div>
                    <div><dt>تحت الصيانة</dt><dd>{{ $cranes['maintenance'] }}</dd></div>
                    <div><dt>متوقفة</dt><dd>{{ $cranes['stopped'] }}</dd></div>
                    <div><dt>صيانة قريبة</dt><dd>{{ $cranes['soon'] }}</dd></div>
                </dl>
            </section>
        @endif

        @if ($tires->isNotEmpty())
            <section class="ui-panel">
                <h2 class="ui-heading">مخزون المطاط</h2>

                <dl class="ui-figures">
                    @foreach ($tires as $row)
                        <div><dt>{{ $row['site']->name }}، {{ $row['owner']->name }}</dt><dd>{{ $row['balance'] }}</dd></div>
                    @endforeach
                </dl>
            </section>
        @endif
    </div>
</x-filament-panels::page>
