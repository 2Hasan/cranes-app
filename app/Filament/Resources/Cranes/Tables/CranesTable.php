<?php

namespace App\Filament\Resources\Cranes\Tables;

use App\Enums\CraneStatus;
use App\Enums\FaultStatus;
use App\Filament\Resources\Cranes\CraneResource;
use App\Filament\Resources\Cranes\RelationManagers\FaultsRelationManager;
use App\Models\Crane;
use App\Models\ServicePlan;
use App\Models\Site;
use App\Services\CraneAttention;
use App\Services\KmRecorder;
use App\Services\ServiceRecorder;
use App\Services\ServiceSchedule;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class CranesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->contentGrid(['md' => 2, 'xl' => 3])
            ->paginationPageOptions([12, 24, 48])
            ->modifyQueryUsing(function (Builder $query): Builder {
                // Loads each crane's service plans once, for the service column and the ordering below.
                $query->with('servicePlans.serviceRecords')->withCount([
                    'faults as open_faults_count' => fn (Builder $faults) => $faults
                        ->where('status', '!=', FaultStatus::Resolved->value),
                ]);

                // Cranes needing service or with open faults come first.
                $ids = app(CraneAttention::class)->sortedIds(auth()->user());

                if ($ids === []) {
                    return $query;
                }

                $cases = collect($ids)
                    ->map(fn (int $id, int $position): string => "WHEN {$id} THEN {$position}")
                    ->implode(' ');

                return $query->orderByRaw('CASE id '.$cases.' ELSE '.count($ids).' END');
            })
            ->columns([
                Split::make([
                    TextColumn::make('code')
                        ->label('رقم')
                        ->html()
                        ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(
                            '<img class="crane-plate-img" loading="lazy" alt="'.e('رقم الرافعة '.$state).'" src="'
                            .e(route('cranes.plate', ['code' => $state])).'">'
                        ))
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('status')
                        ->label('الحالة')
                        ->badge()
                        ->alignEnd(),
                ]),
                TextColumn::make('open_faults_count')
                    ->label('الأعطال')
                    ->state(fn (Crane $record): int => (int) $record->open_faults_count)
                    ->formatStateUsing(fn (int $state): string => $state > 0
                        ? "يوجد {$state} عطل يحتاج تصليح"
                        : 'لا توجد أعطال مفتوحة')
                    ->icon(fn (int $state): string => $state > 0
                        ? 'heroicon-o-exclamation-triangle'
                        : 'heroicon-o-check-circle')
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->weight('semibold')
                    // Always a link, so every card renders the same way and the bars below keep their width.
                    ->url(fn (Crane $record): string => CraneResource::getUrl('view', ['record' => $record]).'?relation='
                        .array_search(FaultsRelationManager::class, CraneResource::getRelations(), true)),
                Stack::make([
                    TextColumn::make('name')
                        ->label('الاسم')
                        ->weight('semibold')
                        ->searchable()
                        ->placeholder('بدون اسم'),
                    TextColumn::make('type')
                        ->label('النوع')
                        ->color('gray')
                        ->size('sm')
                        ->searchable(),
                ]),
                ViewColumn::make('service_due')
                    ->label('الصيانة')
                    ->view('components.service-progress'),
                Split::make([
                    TextColumn::make('site.name')
                        ->label('الموقع')
                        ->icon('heroicon-o-map-pin')
                        ->color('gray')
                        ->size('sm')
                        ->sortable(),
                    TextColumn::make('current_km')
                        ->label('العداد')
                        // Latin digits: the default numeric format localises to Arabic-Indic digits here.
                        ->formatStateUsing(fn (?int $state): ?string => $state === null ? null : number_format($state))
                        ->suffix(' كم')
                        ->color('gray')
                        ->size('sm')
                        ->alignEnd()
                        ->sortable(),
                ]),
            ])
            ->filters([
                SelectFilter::make('site_id')
                    ->label('الموقع')
                    ->options(fn (): array => Site::query()->pluck('name', 'id')->all()),
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(CraneStatus::class),
                SelectFilter::make('service')
                    ->label('الصيانة')
                    ->options(['late' => 'متأخرة', 'soon' => 'قريبة'])
                    ->query(function (Builder $query, array $data): Builder {
                        $states = ['late' => ServiceSchedule::STATE_LATE, 'soon' => ServiceSchedule::STATE_SOON];

                        if (! isset($states[$data['value'] ?? null])) {
                            return $query;
                        }

                        return $query->whereIn('id', app(CraneAttention::class)
                            ->idsWithServiceState(auth()->user(), $states[$data['value']]));
                    }),
                SelectFilter::make('faults')
                    ->label('الأعطال')
                    ->options(['open' => 'فيها أعطال غير مصلحة'])
                    ->query(function (Builder $query, array $data): Builder {
                        if (($data['value'] ?? null) !== 'open') {
                            return $query;
                        }

                        return $query->whereIn('id', app(CraneAttention::class)->idsWithOpenFaults(auth()->user()));
                    }),
            ])
            ->recordActions([
                Action::make('recordKm')
                    ->label('تسجيل عداد')
                    ->icon('heroicon-o-arrow-path')
                    ->schema([
                        TextInput::make('km')
                            ->label('قراءة العداد (كم)')
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                    ])
                    ->fillForm(fn (Crane $record): array => ['km' => $record->current_km])
                    ->action(function (Crane $record, array $data): void {
                        try {
                            app(KmRecorder::class)->record($record, (int) $data['km'], auth()->user());
                        } catch (ValidationException $exception) {
                            // A refused reading is shown to the user instead of failing silently.
                            Notification::make()
                                ->title('لم يتم تسجيل العداد')
                                ->body(collect($exception->errors())->flatten()->first())
                                ->danger()
                                ->persistent()
                                ->send();

                            throw new Halt;
                        }
                    })
                    ->successNotificationTitle('تم تسجيل القراءة')
                    ->visible(fn (): bool => auth()->user()?->can('km.record') ?? false),
                Action::make('recordService')
                    ->label('تسجيل سيرفس')
                    ->icon('heroicon-o-wrench')
                    ->schema([
                        Select::make('service_plan_id')
                            ->label('أي سيرفس تم؟')
                            ->options(fn (Crane $record): array => $record->servicePlans()->pluck('name', 'id')->all())
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?int $state, Set $set): void {
                                $plan = ServicePlan::query()->with('crane')->find($state);

                                if ($plan === null || $plan->crane === null) {
                                    return;
                                }

                                $suggested = app(ServiceRecorder::class)->suggestedNext($plan, $plan->crane->current_km);

                                $set('next_service_date', $suggested['next_service_date']);
                                $set('next_service_km', $suggested['next_service_km']);
                            }),
                        DatePicker::make('next_service_date')
                            ->label('موعد الصيانة القادمة (التاريخ)')
                            // The browser's own date input re-renders while typing and reverts; this picker does not.
                            ->native(false),
                        TextInput::make('next_service_km')
                            ->label('موعد الصيانة القادمة (العداد كم)')
                            ->helperText('إذا وصل عداد الرافعة لهذا الرقم تحتاج صيانة، حتى لو ما وصل التاريخ. حدد التاريخ أو العداد أو الاثنين.')
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('technician_name')
                            ->label('الفني')
                            ->maxLength(120),
                    ])
                    // fillForm replaces the whole form state, so the suggested values are set here.
                    ->fillForm(function (Crane $record): array {
                        $urgentPlanId = app(ServiceSchedule::class)->for($record)['urgent']['id'] ?? null;
                        $plan = $urgentPlanId === null ? null : ServicePlan::query()->find($urgentPlanId);

                        if ($plan === null) {
                            return [];
                        }

                        return ['service_plan_id' => $plan->getKey()]
                            + app(ServiceRecorder::class)->suggestedNext($plan, $record->current_km);
                    })
                    ->action(function (Crane $record, array $data): void {
                        try {
                            app(ServiceRecorder::class)->record(
                                $record,
                                $record->servicePlans()->findOrFail($data['service_plan_id']),
                                filled($data['next_service_date'] ?? null) ? Carbon::parse($data['next_service_date']) : null,
                                filled($data['next_service_km'] ?? null) ? (int) $data['next_service_km'] : null,
                                auth()->user(),
                                $data['technician_name'] ?? null,
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->title('لم يتم تسجيل السيرفس')
                                ->body(collect($exception->errors())->flatten()->first())
                                ->danger()
                                ->persistent()
                                ->send();

                            throw new Halt;
                        }
                    })
                    ->successNotificationTitle('تم تسجيل السيرفس')
                    ->visible(fn (Crane $record): bool => (auth()->user()?->can('maintenance.create') ?? false)
                        && $record->servicePlans()->exists()),
                ActionGroup::make([
                    Action::make('correctKm')
                        ->label('تصحيح آخر قراءة')
                        ->icon('heroicon-o-arrow-path-rounded-square')
                        ->modalHeading('تصحيح آخر قراءة للعداد')
                        ->modalDescription('يُستخدم لتصحيح قراءة كُتبت بالخطأ. القراءة المصححة لا يمكن أن تكون أقل من القراءة قبلها.')
                        ->schema([
                            TextInput::make('km')
                                ->label('القراءة الصحيحة (كم)')
                                ->numeric()
                                ->minValue(0)
                                ->required(),
                            Toggle::make('allow_below_previous')
                                ->label('السماح بقراءة أقل من القراءة قبلها')
                                ->helperText('استخدمه فقط إذا كانت القراءة السابقة نفسها غلط.')
                                ->default(false),
                        ])
                        ->fillForm(fn (Crane $record): array => ['km' => $record->current_km])
                        ->action(function (Crane $record, array $data): void {
                            try {
                                app(KmRecorder::class)->correctLatest(
                                    $record,
                                    (int) $data['km'],
                                    (bool) ($data['allow_below_previous'] ?? false),
                                );
                            } catch (ValidationException $exception) {
                                Notification::make()
                                    ->title('لم يتم تصحيح القراءة')
                                    ->body(collect($exception->errors())->flatten()->first())
                                    ->danger()
                                    ->persistent()
                                    ->send();

                                throw new Halt;
                            }
                        })
                        ->successNotificationTitle('تم تصحيح القراءة')
                        ->visible(fn (): bool => auth()->user()?->can('crane.manage') ?? false),
                    Action::make('report')
                        ->label('تقرير PDF')
                        ->icon('heroicon-o-document-text')
                        ->url(fn (Crane $record): string => route('cranes.report', $record), shouldOpenInNewTab: true)
                        ->visible(fn (): bool => auth()->user()?->can('report.export') ?? false),
                    CraneResource::editAction(),
                ])
                    ->label('المزيد')
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm'),
            ]);
    }
}
