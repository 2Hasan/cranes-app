{{-- An employee's leave balances, the leave of the year and each change of the balance. Needs: $statement, as
     LeaveStatement gives it. The details dialog and the employee's own page both use it. --}}
<section class="ui-panel">
    <h3 class="ui-heading">رصيد الإجازات</h3>
    <div class="ui-scroll">
        <table class="ui-table">
            <thead><tr><th>النوع</th><th>أُضيف</th><th>خُصم</th><th>المتبقي</th></tr></thead>
            <tbody>
                @foreach ($statement['balances'] as $balance)
                    <tr>
                        <th>{{ $balance['type'] }}</th>
                        <td>{{ $balance['added'] }}</td>
                        <td>{{ $balance['deducted'] }}</td>
                        <td><b>@if ($balance['remaining'] < 0)<span dir="ltr">{{ $balance['remaining'] }}</span> يوم @else{{ \App\Services\ArabicCount::days($balance['remaining']) }}@endif</b></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<section class="ui-panel">
    <h3 class="ui-heading">الإجازات المعتمدة في سنة {{ $statement['year'] }}</h3>
    @forelse ($statement['taken'] as $taken)
        <div class="ui-row"><span>{{ $taken['type'] }}</span><b class="ui-row-end">{{ $taken['length'] }}</b></div>
    @empty
        <p class="ui-empty">لا توجد إجازات معتمدة في هذه السنة.</p>
    @endforelse
</section>

<section class="ui-panel">
    <h3 class="ui-heading">حركات الرصيد</h3>
    @forelse ($statement['movements'] as $movement)
        <div class="ui-row flex-nowrap">
            <span>{{ $movement['reason'] }} <span class="ui-muted block">{{ $movement['type'] }}، {{ $movement['date'] }}</span></span>
            <span class="ui-row-end"><b dir="ltr">{{ $movement['amount'] > 0 ? '+' : '' }}{{ $movement['amount'] }}</b></span>
        </div>
    @empty
        <p class="ui-empty">لم يُضف إلى الرصيد شيء بعد.</p>
    @endforelse
</section>
