<?php

namespace App\Filament\Resources\LeaveBalances;

use App\Enums\AdminNavigation;
use App\Filament\Resources\LeaveBalances\Pages\ManageLeaveBalances;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Services\ArabicCount;
use App\Services\LeaveLedger;
use App\Services\LeaveStatement;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use UnitEnum;

/**
 * Every employee, shift and day staff, with what is left of each leave balance and the leave of the year.
 */
class LeaveBalanceResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $slug = 'leave-balances';

    protected static ?string $modelLabel = 'رصيد إجازات';

    protected static ?string $pluralModelLabel = 'أرصدة الإجازات';

    protected static ?string $navigationLabel = 'أرصدة الإجازات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Leave;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        $today = CarbonImmutable::today();
        $types = LeaveType::query()->where('has_balance', true)->orderBy('id')->get();
        $statement = app(LeaveStatement::class);

        return $table
            ->query(Employee::query()
                ->with(['leaveRequests' => fn (HasMany $leaves) => $statement->ofYear($leaves, $today)])
                ->withSum($types->mapWithKeys(fn (LeaveType $type): array => [
                    "leaveLedger as balance_{$type->getKey()}" => fn (Builder $entries) => $entries->where('leave_type_id', $type->getKey()),
                ])->all(), 'amount'))
            ->defaultSort('full_name')
            ->columns([
                TextColumn::make('full_name')
                    ->label('الموظف')
                    ->weight('semibold')
                    ->description(fn (Employee $record): string => (string) $record->employee_number)
                    ->searchable(['full_name', 'employee_number'])
                    ->sortable(),
                ...$types->map(fn (LeaveType $type): TextColumn => TextColumn::make("balance_{$type->getKey()}")
                    ->label('رصيد '.$type->label())
                    ->state(fn (Employee $record): int => (int) $record->getAttribute("balance_{$type->getKey()}"))
                    ->formatStateUsing(fn (int $state): string => self::days($state))
                    ->color(fn (int $state): ?string => $state < 0 ? 'danger' : null)
                    ->sortable())->all(),
                TextColumn::make('taken')
                    ->label('إجازات سنة '.app(LeaveLedger::class)->leaveYear($today))
                    ->state(fn (Employee $record): array => array_map(
                        fn (array $row): string => $row['type'].': '.$row['length'],
                        $statement->taken($record, $today),
                    ))
                    ->listWithLineBreaks()
                    ->placeholder('لا توجد'),
            ])
            ->recordActions([
                self::detailsAction()->label('التفاصيل'),
            ])
            ->recordAction('leaveDetails')
            ->emptyStateHeading('لا يوجد موظفون');
    }

    /** One employee's leave in detail. The staff lists show it too. */
    public static function detailsAction(): Action
    {
        return Action::make('leaveDetails')
            ->label('الإجازات')
            ->color('gray')
            ->visible(fn (): bool => self::canViewAny())
            ->modalHeading(fn (Employee $record): string => 'إجازات '.$record->full_name)
            ->modalContent(fn (Employee $record): View => view('filament.leave.details', [
                'statement' => app(LeaveStatement::class)->build($record, CarbonImmutable::today()),
            ]))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('إغلاق');
    }

    /** A balance in words. One below zero keeps its sign in front of the number. */
    private static function days(int $days): string
    {
        return $days < 0 ? "\u{200E}{$days}\u{200F} يوم" : ArabicCount::days($days);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLeaveBalances::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('leave.approve') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
