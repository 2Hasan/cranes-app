<?php

namespace App\Filament\Resources\Rosters\RelationManagers;

use App\Models\CallSign;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Services\CallSigns;
use App\Services\RosterEditor;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class EntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'entries';

    protected static ?string $title = 'الإدخالات';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where('roster_version_id', $this->getOwnerRecord()->latestVersion()?->getKey()))
            ->defaultSort('work_date')
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('work_date')->label('التاريخ')->date('Y-m-d')->sortable(),
                TextColumn::make('shiftType.name')
                    ->label('النوبة')
                    ->placeholder(fn (RosterEntry $record): string => $record->off_label ?? 'راحة'),
                TextColumn::make('callSign.code')->label('النداء')->placeholder('—'),
                TextColumn::make('status')->label('الحالة')->badge(),
            ])
            ->recordActions([
                Action::make('changeShift')
                    ->label('تغيير النوبة')
                    ->visible(fn (): bool => auth()->user()?->can('rosters.manage') ?? false)
                    ->schema([
                        Select::make('shift_type_id')
                            ->label('النوبة (فارغ يعني راحة)')
                            ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                            ->nullable(),
                        TextInput::make('reason')
                            ->label('سبب التجاوز (يُطلب فقط عند تحذير)')
                            ->maxLength(500),
                    ])
                    ->action(function (RosterEntry $record, array $data): void {
                        $shift = filled($data['shift_type_id'] ?? null) ? ShiftType::query()->find($data['shift_type_id']) : null;

                        try {
                            app(RosterEditor::class)->setShift($record, $shift, $data['reason'] ?? null);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->title('لم يُحفظ التعديل')
                                ->body(collect($exception->errors())->flatten()->implode(' '))
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        Notification::make()->title('تم تحديث النوبة')->success()->send();
                    }),
                Action::make('changeSign')
                    ->label('تغيير النداء')
                    ->visible(fn (): bool => auth()->user()?->can('callsigns.manage') ?? false)
                    ->schema([
                        Select::make('call_sign_id')
                            ->label('النداء')
                            ->options(fn (): array => CallSign::query()->where('is_active', true)->orderBy('sort_order')->pluck('code', 'id')->all())
                            ->required(),
                        TextInput::make('reason')->label('سبب التغيير')->required()->maxLength(500),
                    ])
                    ->action(function (RosterEntry $record, array $data): void {
                        try {
                            app(CallSigns::class)->setManual(
                                $record,
                                CallSign::query()->findOrFail($data['call_sign_id']),
                                auth()->user(),
                                $data['reason'],
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُحفظ النداء')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم تغيير النداء')->success()->send();
                    }),
            ]);
    }
}
