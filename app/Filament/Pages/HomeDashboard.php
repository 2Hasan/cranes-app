<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CoverAssignments\CoverAssignmentResource;
use App\Filament\Resources\Cranes\CraneResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\PointClaims\PointClaimResource;
use App\Filament\Resources\PointsEntries\PointsEntryResource;
use App\Filament\Resources\Rosters\RosterResource;
use App\Filament\Resources\Tires\TireTransferResource;
use App\Models\CoverAssignment;
use App\Models\LeaveRequest;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Services\HomeFigures;
use App\Services\TireStock;
use Filament\Actions\Action;
use Filament\Pages\Dashboard;

/**
 * The home page, in the order the day is run: what waits for a decision, who is at work and who is away, then the
 * cranes and the tire stock. A part is hidden from a user who cannot open the pages behind it.
 */
class HomeDashboard extends Dashboard
{
    protected static ?string $title = 'الرئيسية';

    protected string $view = 'filament.pages.home';

    public function getHeading(): string
    {
        return now()->locale('ar')->translatedFormat('l، j F Y');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('sheet')
                ->label('جدول اليوم')
                ->icon('heroicon-o-document-text')
                ->visible(fn (): bool => DailySheetPage::canAccess())
                ->url(fn (): string => DailySheetPage::getUrl()),
            Action::make('leave')
                ->label('طلب إجازة')
                ->icon('heroicon-o-plus')
                ->color('gray')
                ->visible(fn (): bool => LeaveRequestResource::canViewAny() && auth()->user()->can('leave.request'))
                ->url(fn (): string => LeaveRequestResource::getUrl('index', ['tableAction' => 'submit'])),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $figures = app(HomeFigures::class);
        $user = auth()->user();
        $cranes = $user->can('crane.view') ? $figures->cranes($user) : null;
        $seesPeople = $user->can('employees.view');

        return [
            'waiting' => $this->waiting($figures, $cranes),
            'today' => $seesPeople ? $figures->today() : null,
            'people' => $seesPeople ? $figures->people() : null,
            'cranes' => $cranes,
            'tires' => $user->hasAnyPermission(TireTransferResource::PERMISSIONS) ? app(TireStock::class)->balances() : collect(),
        ];
    }

    /**
     * What waits for the user, each with the page that settles it.
     *
     * @param  array<string, int>|null  $cranes
     * @return list<array{label: string, count: ?int, url: string, urgent: bool}>
     */
    private function waiting(HomeFigures $figures, ?array $cranes): array
    {
        $rows = [];

        if (auth()->user()->can('rosters.approve')) {
            $rosters = $figures->rostersToApprove();
            $rows[] = [
                'label' => 'جداول نوبات لم تُعتمد',
                'count' => $rosters->count(),
                'url' => $rosters->count() === 1
                    ? RosterResource::getUrl('view', ['record' => $rosters->first()])
                    : RosterResource::getUrl(),
            ];
        }

        if (auth()->user()->can('rosters.manage') && ($gap = $figures->scheduleGap()) !== null) {
            $rows[] = ['label' => $gap, 'count' => null, 'url' => RosterResource::getUrl('index', ['action' => 'generate'])];
        }

        if (LeaveRequestResource::canViewAny()) {
            $rows[] = [
                'label' => 'طلبات إجازة',
                'count' => LeaveRequest::query()->where('status', LeaveRequest::STATUS_REQUESTED)->count(),
                'url' => LeaveRequestResource::getUrl(),
            ];
        }

        if (CoverAssignmentResource::canViewAny()) {
            $rows[] = [
                'label' => 'طلبات تغطية',
                'count' => CoverAssignment::query()->where('status', CoverAssignment::STATUS_REQUESTED)->count(),
                'url' => CoverAssignmentResource::getUrl(),
            ];
        }

        if (PointsEntryResource::canViewAny()) {
            $rows[] = [
                'label' => 'إضافات نقاط',
                'count' => PointsLedgerEntry::query()->where('status', PointsLedgerEntry::STATUS_PENDING)->count(),
                'url' => PointsEntryResource::getUrl('index', ['filters' => ['status' => ['value' => PointsLedgerEntry::STATUS_PENDING]]]),
            ];
        }

        if (PointClaimResource::canViewAny()) {
            $rows[] = [
                'label' => 'طلبات صرف مكافأة',
                'count' => PointClaim::query()->where('status', PointClaim::STATUS_REQUESTED)->count(),
                'url' => PointClaimResource::getUrl('index', ['filters' => ['status' => ['value' => PointClaim::STATUS_REQUESTED]]]),
            ];
        }

        if ($cranes !== null) {
            $rows[] = ['label' => 'رافعات تأخرت صيانتها', 'count' => $cranes['late'], 'url' => $this->cranesUrl('service', 'late'), 'urgent' => true];
            $rows[] = ['label' => 'أعطال عالية أو حرجة لم تُحل', 'count' => $cranes['faults'], 'url' => $this->cranesUrl('faults', 'open'), 'urgent' => true];
        }

        return collect($rows)
            ->reject(fn (array $row): bool => $row['count'] === 0)
            ->map(fn (array $row): array => ['urgent' => false, ...$row])
            ->values()
            ->all();
    }

    private function cranesUrl(string $filter, string $value): string
    {
        return CraneResource::getUrl('index', ['filters' => [$filter => ['value' => $value]]]);
    }
}
