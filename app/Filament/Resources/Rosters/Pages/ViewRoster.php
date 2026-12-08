<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Filament\Resources\Rosters\RosterResource;
use App\Models\Roster;
use App\Services\RosterChecker;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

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
        ];
    }
}
