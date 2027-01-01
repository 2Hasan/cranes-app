{{-- The table of who is owed a leave on a day, in the order they should get it, to mark those who go. The ones with no
     shift that day are under the others and cannot be marked. A form field; needs: $rows, as LeavePriority gives them. --}}
@php($statePath = $getStatePath())
@php($days = fn (int $count): string => $count === 0 ? '—' : ($count < 0 ? "\u{200E}{$count}" : (string) $count))

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($rows === [])
        <p class="ui-empty">لا يوجد من له رصيد إجازات تعويضية أو إضافية في جدول هذا اليوم.</p>
    @else
        <p class="ui-muted">الأول من قُطعت راحته أو إجازته، ثم من له إجازة إضافية. يُخصم يوم من التعويضية أولاً.</p>

        <table class="ui-table ui-owed">
            <thead>
                <tr>
                    <th scope="col">الموظف</th>
                    <th scope="col">تعويضية</th>
                    <th scope="col">إضافية</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr wire:key="owed-{{ $row['employee_id'] }}" @class(['is-off' => ! $row['can_take']])>
                        <th scope="row">
                            <label>
                                <input type="checkbox" value="{{ $row['employee_id'] }}" {{ $applyStateBindingModifiers('wire:model') }}="{{ $statePath }}" @disabled(! $row['can_take'])>
                                <span>
                                    {{ $row['name'] }}
                                    <small>
                                        <b>{{ $row['group'] }}</b>
                                        <span class="ui-chip kind-{{ $row['kind'] }}">{{ $row['state'] }}</span>
                                        @if ($row['since'] !== null)
                                            <span class="ui-muted">قُطعت يوم {{ \Carbon\CarbonImmutable::parse($row['since'])->format('j/n') }}</span>
                                        @endif
                                    </small>
                                </span>
                            </label>
                        </th>
                        <td>{{ $days($row['compensatory']) }}</td>
                        <td>{{ $days($row['extra']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-dynamic-component>
