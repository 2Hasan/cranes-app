<x-filament-panels::page>
    @php($data = $this->getDashboard())

    <section class="ui-panel">
        <dl class="ui-figures">
            @foreach ([
                'الرصيد الحالي' => $data['summary']['balance'],
                'المكتسبة هذا الشهر' => $data['summary']['earnedThisMonth'],
                'المستبدلة' => $data['summary']['usedTotal'],
                'إضافات بانتظار الاعتماد' => $data['summary']['earningsWaiting'],
                'مكافآت بانتظار الاعتماد' => $data['summary']['rewardsWaiting'],
                'مكافآت معتمدة' => $data['summary']['rewardsApproved'],
            ] as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ number_format($value) }}</dd></div>
            @endforeach
        </dl>
    </section>

    <div class="ui-pair">
        <section class="ui-panel">
            <h2 class="ui-heading">أعلى الموظفين نقاطاً</h2>
            @forelse ($data['top'] as $row)
                <div class="ui-row"><span>{{ $row['name'] }}</span><b class="ui-row-end">{{ number_format($row['points']) }}</b></div>
            @empty
                <p class="ui-empty">لا توجد نقاط معتمدة بعد.</p>
            @endforelse
        </section>

        <section class="ui-panel">
            <h2 class="ui-heading">مجموع نقاط كل مجموعة</h2>
            @forelse ($data['groups'] as $row)
                <div class="ui-row"><span>{{ $row['name'] }}</span><b class="ui-row-end">{{ number_format($row['points']) }}</b></div>
            @empty
                <p class="ui-empty">لا توجد مجموعات نشطة.</p>
            @endforelse
        </section>

        <section class="ui-panel">
            <h2 class="ui-heading">الموظفون القريبون من المكافأة</h2>
            @forelse ($data['near'] as $row)
                <div class="ui-row">
                    <span>{{ $row['name'] }}</span>
                    <span class="ui-muted">{{ $row['rule'] }}</span>
                    <span class="ui-row-end"><span class="ui-muted">الرصيد {{ number_format($row['balance']) }}، ينقص</span> <b>{{ number_format($row['missing']) }}</b></span>
                </div>
            @empty
                <p class="ui-empty">لا يوجد موظفون قريبون من مكافأة.</p>
            @endforelse
        </section>

        <section class="ui-panel">
            <h2 class="ui-heading">المكافآت المستحقة وغير المعتمدة</h2>
            @forelse ($data['pendingClaims'] as $row)
                <div class="ui-row">
                    <span>{{ $row['name'] }}</span>
                    <span class="ui-muted">{{ $row['rule'] }}</span>
                    <span class="ui-row-end"><x-filament::badge :color="\App\Models\PointClaim::statusColor($row['status'])">{{ \App\Models\PointClaim::statusLabel($row['status']) }}</x-filament::badge></span>
                </div>
            @empty
                <p class="ui-empty">لا توجد مكافآت بانتظار الاعتماد.</p>
            @endforelse
        </section>
    </div>
</x-filament-panels::page>
