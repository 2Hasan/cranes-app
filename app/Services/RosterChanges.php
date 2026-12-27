<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** What several versions change in the versions before them, in words, for whoever approves them. */
class RosterChanges
{
    public function __construct(private RosterVersioner $versioner) {}

    /**
     * How many shifts got another call sign than in the version before, besides the changes that describe() lists.
     *
     * @param  Collection<int, RosterVersion>  $versions
     */
    public function signs(Collection $versions): int
    {
        return $versions->sum(function (RosterVersion $version): int {
            $previous = $this->previous($version);

            return $previous === null ? 0 : $this->versioner->changedSigns($previous, $version);
        });
    }

    /**
     * @param  Collection<int, RosterVersion>  $versions
     * @return list<array{name: string, date: string, before: string, after: string}>
     */
    public function describe(Collection $versions): array
    {
        $changes = $versions->flatMap(function (RosterVersion $version): array {
            $previous = $this->previous($version);

            return $previous === null ? [] : $this->versioner->diff($previous, $version);
        });

        $names = Employee::withTrashed()->whereKey($changes->pluck('employee_id')->unique())->pluck('full_name', 'id');
        $states = ShiftType::query()->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int $id): array => ['shift:'.$id => $name])
            ->merge(['off:off' => 'راحة', 'off:leave' => 'إجازة', 'off:absent' => 'غياب'])
            ->merge(RosterVersioner::namedOffLabels($changes->all()));

        return $changes
            ->sortBy('date')
            ->map(fn (array $change): array => [
                'name' => $names[$change['employee_id']] ?? '',
                'date' => CarbonImmutable::parse($change['date'])->locale('ar')->translatedFormat('l j/n'),
                'before' => $states[$change['before']] ?? 'خارج الجدول',
                'after' => $states[$change['after']] ?? 'خارج الجدول',
            ])
            ->values()
            ->all();
    }

    private function previous(RosterVersion $version): ?RosterVersion
    {
        return $version->roster->versions()
            ->where('version_no', '<', $version->version_no)
            ->orderByDesc('version_no')
            ->first();
    }
}
