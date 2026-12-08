<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Exports\RosterExport;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\Employee;
use App\Models\Roster;
use App\Models\ShiftType;
use App\Services\RosterApprover;
use App\Services\RosterChecker;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterVersioner;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class ViewRoster extends ViewRecord
{
    protected static string $resource = RosterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('findings')
                ->label('المخالفات والنقص')
                ->color('warning')
                ->modalHeading('المخالفات والنقص')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(fn (Roster $record) => view(
                    'filament.rosters.findings',
                    $record->latestVersion() === null
                        ? ['findings' => [], 'understaffed' => []]
                        : app(RosterChecker::class)->check($record->latestVersion()),
                )),
            Action::make('grid')
                ->label('الشبكة')
                ->color('gray')
                ->modalHeading('الجدول كشبكة')
                ->modalWidth('full')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(fn (Roster $record) => view(
                    'filament.rosters.grid',
                    $record->latestVersion() === null
                        ? ['dates' => [], 'rows' => []]
                        : app(RosterGrid::class)->build($record->latestVersion()),
                )),
            Action::make('approve')
                ->label('اعتماد الجدول')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->visible(fn (Roster $record): bool => (auth()->user()?->can('rosters.approve') ?? false)
                    && $record->latestVersion() !== null
                    && ! $record->latestVersion()->isApproved())
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب الاعتماد (مطلوب عند وجود تحذيرات)')
                        ->maxLength(500),
                ])
                ->requiresConfirmation()
                ->action(function (Roster $record, array $data): void {
                    try {
                        app(RosterApprover::class)->approve($record->latestVersion(), auth()->user(), $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُعتمد الجدول')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('تم اعتماد الجدول')->success()->send();
                }),
            Action::make('newVersion')
                ->label('تعديل بنسخة جديدة')
                ->color('warning')
                ->visible(fn (Roster $record): bool => (auth()->user()?->can('rosters.manage') ?? false)
                    && $record->latestVersion()?->isApproved() === true)
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب التعديل على الجدول المعتمد')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (Roster $record, array $data): void {
                    try {
                        app(RosterVersioner::class)->newDraft($record, auth()->user(), $data['reason']);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم تُنشأ النسخة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                        return;
                    }

                    Notification::make()->title('أُنشئت نسخة مسودة جديدة')->success()->send();
                }),
            Action::make('diff')
                ->label('مقارنة بالنسخة السابقة')
                ->color('gray')
                ->visible(fn (Roster $record): bool => $record->versions()->count() >= 2)
                ->modalHeading('الفروق بين النسختين')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(function (Roster $record): View {
                    $newer = $record->latestVersion();
                    $older = $record->versions()->where('version_no', $newer->version_no - 1)->first();

                    $changes = $older === null ? [] : app(RosterVersioner::class)->diff($older, $newer);

                    $labels = ShiftType::query()->pluck('name', 'id')
                        ->mapWithKeys(fn (string $name, int $id): array => ['shift:'.$id => $name])
                        ->merge(['off:off' => 'راحة', 'off:leave' => 'إجازة', 'off:absent' => 'غياب'])
                        ->all();

                    return view('filament.rosters.diff', [
                        'older' => $older,
                        'newer' => $newer,
                        'changes' => $changes,
                        'names' => Employee::query()
                            ->whereIn('id', collect($changes)->pluck('employee_id'))
                            ->pluck('full_name', 'id')
                            ->all(),
                        'labels' => $labels,
                    ]);
                }),
            Action::make('pdf')
                ->label('تصدير PDF')
                ->color('gray')
                ->action(fn (Roster $record) => response()->streamDownload(function () use ($record): void {
                    echo app(RosterReportPdf::class)->render($record->latestVersion());
                }, 'roster-'.$record->getKey().'.pdf', ['Content-Type' => 'application/pdf'])),
            Action::make('excel')
                ->label('تصدير Excel')
                ->color('gray')
                ->action(fn (Roster $record) => Excel::download(
                    new RosterExport($record->latestVersion(), app(RosterGrid::class)),
                    'roster-'.$record->getKey().'.xlsx',
                )),
        ];
    }
}
