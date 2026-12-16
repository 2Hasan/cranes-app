{{-- Those not on a shift, one column for each reason, under the shifts. Needs: $away (label, groups and people per
     column), $interactive, and when interactive $awayTargets (where each column moves a picked person, or null). --}}
<div class="sheet-away">
    @include('reports.sheet-table', [
        'showDay' => false,
        'headers' => array_map(fn (array $column): array => ['title' => $column['label'], 'group' => $column['groups']], $away),
        'lines' => \App\Services\SheetLayout::lines(array_column($away, 'people'), 1),
        'targets' => $interactive ? $awayTargets : [],
    ])
</div>
