<x-filament-panels::page>
    @php($month = $this->monthView())
    @php($today = now()->toDateString())

    <section class="ui-panel">
        {{ $this->content }}
    </section>

    <section class="ui-cal" aria-label="أيام الشهر">
        @foreach ($this->weekdayLabels() as $label)
            <div class="ui-cal-weekday">{{ $label }}</div>
        @endforeach

        @foreach ($month['days'] as $day)
            <div @class(['ui-cal-day', 'is-outside' => ! $day['inMonth'], 'is-empty' => $day['count'] === 0, 'is-today' => $day['date'] === $today, 'is-over' => $day['overLimit']])>
                <div class="ui-cal-date">
                    <b>{{ \Carbon\CarbonImmutable::parse($day['date'])->day }}</b>
                    <span class="ui-cal-name">{{ \Carbon\CarbonImmutable::parse($day['date'])->locale('ar')->translatedFormat('l') }}</span>
                    @if ($month['limit'] !== null)
                        <span class="ui-row-end ui-muted">{{ $day['count'] }} من {{ $month['limit'] }}</span>
                    @endif
                </div>
                @if ($day['overLimit'])
                    <p class="ui-cal-over">تجاوز الحد</p>
                @endif
                <ul>
                    @foreach ($day['people'] as $person)
                        <li class="kind-leave">{{ $person }}</li>
                    @endforeach
                </ul>
            </div>
        @endforeach

        @if (collect($month['days'])->every(fn (array $day): bool => ! $day['inMonth'] || $day['count'] === 0))
            <p class="ui-cal-none ui-empty">لا توجد إجازات في هذا الشهر.</p>
        @endif
    </section>

    <section class="ui-panel">
        <h2 class="ui-heading">الإجازات المعتمدة في كل شهر</h2>
        <dl class="ui-figures">
            @foreach ($this->yearView() as $row)
                <div><dt>{{ \Carbon\CarbonImmutable::createFromFormat('!Y-m', $row['month'])->locale('ar')->translatedFormat('F') }}</dt><dd>{{ $row['requests'] }}</dd></div>
            @endforeach
        </dl>
    </section>
</x-filament-panels::page>
