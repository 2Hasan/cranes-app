<x-filament-panels::page>
    @php($when = fn (?string $at): string => $at === null ? 'لا توجد' : \Carbon\CarbonImmutable::parse($at)->locale('ar')->translatedFormat('l j/n، H:i'))
    @php($blocked = $preview !== null && collect($preview['findings'])->contains('severity', 'block'))

    <div class="ui-split">
        <section class="ui-panel">
            {{ $this->content }}
        </section>

        <section class="ui-panel ui-stack">
            <h2 class="ui-heading">أثر النقل على الجدول</h2>

            @if ($preview === null)
                <p class="ui-muted">اختر الموظف والمجموعة الجديدة وتاريخ السريان ليظهر هنا ما سيتغير قبل التأكيد.</p>
            @else
                <p><b>من {{ $preview['from'] ?? 'خارج المجموعات' }} إلى {{ $preview['to'] }}</b></p>

                <dl class="ui-facts">
                    <div><dt>آخر نوبة عمل قبل النقل</dt><dd>{{ $when($preview['last_worked']) }}</dd></div>
                    <div><dt>النوبة التي كانت قادمة في المجموعة القديمة</dt><dd>{{ $when($preview['next_in_old_group']) }}</dd></div>
                    <div><dt>أول نوبة في المجموعة الجديدة</dt><dd>{{ $when($preview['first_in_new_group']) }}</dd></div>
                    <div><dt>الراحة بينهما</dt><dd>{{ $preview['rest_hours'] === null ? 'لا تُحسب' : \App\Services\ArabicCount::hours($preview['rest_hours']) }}</dd></div>
                    <div><dt>نمط الدوام الجديد</dt><dd>{{ $preview['new_pattern'] ?? 'لا يوجد نمط بعد' }}</dd></div>
                    @if ($preview['conflicts'] > 0)
                        <div><dt>نوبات له في المجموعة الجديدة من قبل</dt><dd>{{ $preview['conflicts'] }}</dd></div>
                    @endif
                    @foreach ($preview['leaves'] as $leave)
                        <div><dt>إجازة معتمدة بعد النقل</dt><dd>{{ $leave }}</dd></div>
                    @endforeach
                </dl>

                @foreach ($preview['findings'] as $finding)
                    <div class="ui-note {{ $finding['severity'] === 'block' ? 'is-danger' : '' }}"><p>{{ $finding['message'] }}</p></div>
                @endforeach
            @endif

            @if ($blocked)
                <p class="ui-muted">لا يمكن النقل بهذا التاريخ. اختر تاريخاً آخر.</p>
            @else
                <div>{{ $this->confirmAction }}</div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
