<?php

namespace App\Filament\Resources\PointClaims;

use App\Enums\AdminNavigation;
use App\Filament\Resources\PointClaims\Pages\ManagePointClaims;
use App\Models\PointClaim;
use App\Services\ArabicCount;
use App\Services\LeaveLedger;
use App\Services\RewardService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Reward claims. Approval takes the points and credits the leave in one step; a second approval is refused.
 */
class PointClaimResource extends Resource
{
    protected static ?string $model = PointClaim::class;

    protected static ?string $modelLabel = 'استحقاق مكافأة';

    protected static ?string $pluralModelLabel = 'استحقاقات المكافآت';

    protected static ?string $navigationLabel = 'استحقاقات المكافآت';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(PointClaim::query()->with(['employee', 'rule', 'leaveCredit.leaveType'])->latest('id'))
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('rule.name')->label('المكافأة'),
                TextColumn::make('points_snapshot')->label('النقاط')->numeric(),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => PointClaim::statusLabel($state))
                    ->color(fn (string $state): string => PointClaim::statusColor($state)),
                TextColumn::make('leave_credit')
                    ->label('أُضيف إلى رصيد الإجازات')
                    ->state(fn (PointClaim $record): ?string => match (true) {
                        $record->leaveCredit !== null => ArabicCount::days($record->leaveCredit->amount).'، '.$record->leaveCredit->leaveType->name,
                        $record->isMissingLeaveCredit() => 'لم يُضف إلى الرصيد',
                        ! $record->rule->givesLeave() => 'مكافأة مالية، بلا أيام',
                        default => null,
                    })
                    ->color(fn (PointClaim $record): ?string => $record->isMissingLeaveCredit() ? 'danger' : null)
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(collect([
                        PointClaim::STATUS_ELIGIBLE,
                        PointClaim::STATUS_REQUESTED,
                        PointClaim::STATUS_APPROVED,
                        PointClaim::STATUS_REJECTED,
                    ])->mapWithKeys(fn (string $status): array => [$status => PointClaim::statusLabel($status)])->all()),
            ])
            ->recordActions([
                Action::make('request')
                    ->label('طلب الصرف')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_ELIGIBLE
                        && (auth()->user()?->can('points.manage') ?? false))
                    ->action(function (PointClaim $record): void {
                        app(RewardService::class)->request($record);

                        Notification::make()->title('تم تقديم طلب الصرف')->success()->send();
                    }),
                Action::make('approve')
                    ->label('اعتماد وصرف')
                    ->color('success')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_REQUESTED
                        && (auth()->user()?->can('rewards.approve') ?? false))
                    ->requiresConfirmation()
                    ->modalDescription(fn (PointClaim $record): string => self::effect($record))
                    ->schema(fn (PointClaim $record): array => self::missingDays($record))
                    ->action(function (PointClaim $record, array $data): void {
                        try {
                            app(RewardService::class)->approve($record, auth()->user(), days: self::days($data));
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم تُصرف المكافأة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم اعتماد المكافأة وصرفها')->body(self::credited($record))->success()->send();
                    }),
                Action::make('credit')
                    ->label('إضافة إلى الرصيد')
                    ->color('success')
                    ->visible(fn (PointClaim $record): bool => $record->isMissingLeaveCredit()
                        && (auth()->user()?->can('rewards.approve') ?? false))
                    ->requiresConfirmation()
                    ->modalDescription('اعتُمدت هذه المكافأة وخُصمت نقاطها، ولم تُضف أيامها إلى رصيد الإجازات. تُضاف الآن مرة واحدة، ولا يُخصم شيء من النقاط.')
                    ->schema(fn (PointClaim $record): array => self::missingDays($record))
                    ->action(function (PointClaim $record, array $data): void {
                        try {
                            app(RewardService::class)->credit($record, auth()->user(), self::days($data));
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُضف إلى الرصيد')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تمت الإضافة إلى الرصيد')->body(self::credited($record))->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->modalSubmitActionLabel('رفض')
                    ->color('danger')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_REQUESTED
                        && (auth()->user()?->can('rewards.approve') ?? false))
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (PointClaim $record, array $data): void {
                        try {
                            app(RewardService::class)->reject($record, auth()->user(), $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُرفض')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم رفض الطلب')->success()->send();
                    }),
            ]);
    }

    /** What approving does, said before it is done. */
    private static function effect(PointClaim $claim): string
    {
        $rule = $claim->rule;
        $gain = match (true) {
            ! $rule->givesLeave() => 'المكافأة قيمة مالية تُسجَّل فقط، ولا تُضاف أيام إلى رصيد الإجازات. إن كانت إجازة فغيّر نوعها في «قواعد المكافآت» أولاً.',
            $rule->isMissingDays() => 'تُضاف الأيام التي تكتبها إلى رصيد «'.app(RewardService::class)->leaveTypeOf($rule)->label().'».',
            default => 'يُضاف إلى رصيد «'.app(RewardService::class)->leaveTypeOf($rule)->label().'»: '.ArabicCount::days((int) $rule->reward_days).'.',
        };

        return "{$claim->employee->full_name}، يُخصم من النقاط: {$claim->points_snapshot}. {$gain}";
    }

    /**
     * The days of leave, asked for only when the rule was saved without them.
     *
     * @return list<TextInput>
     */
    private static function missingDays(PointClaim $claim): array
    {
        if (! $claim->rule->isMissingDays()) {
            return [];
        }

        return [
            TextInput::make('days')
                ->label('عدد أيام الإجازة')
                ->integer()
                ->minValue(1)
                ->required()
                ->helperText('قاعدة المكافأة «'.$claim->rule->name.'» محفوظة بلا عدد أيام. يُحفظ العدد فيها، وتُضاف به أيام المكافآت التي اعتُمدت من قبل.'),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function days(array $data): ?int
    {
        return isset($data['days']) ? (int) $data['days'] : null;
    }

    /** What the reward added and what the balance is now, or nothing when it adds no leave. */
    private static function credited(PointClaim $claim): ?string
    {
        $credit = $claim->refresh()->leaveCredit;

        return $credit === null
            ? null
            : 'أُضيف إلى رصيد «'.$credit->leaveType->label().'»: '.ArabicCount::days($credit->amount)
                .'. الرصيد الآن: '.ArabicCount::days(app(LeaveLedger::class)->balance($claim->employee, $credit->leaveType)).'.';
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePointClaims::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return (auth()->user()?->can('points.manage') ?? false) || (auth()->user()?->can('rewards.approve') ?? false);
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
