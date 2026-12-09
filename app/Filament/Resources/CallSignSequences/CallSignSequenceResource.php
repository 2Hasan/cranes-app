<?php

namespace App\Filament\Resources\CallSignSequences;

use App\Enums\AdminNavigation;
use App\Filament\Resources\CallSignSequences\Pages\ManageCallSignSequences;
use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\CallSignSequenceItem;
use App\Models\WorkGroup;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * The rotation order of a group's call signs. Each group has one sequence.
 */
class CallSignSequenceResource extends Resource
{
    protected static ?string $model = CallSignSequence::class;

    protected static ?string $modelLabel = 'تسلسل نداءات';

    protected static ?string $pluralModelLabel = 'تسلسل النداءات';

    protected static ?string $navigationLabel = 'تسلسل النداءات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::CallSigns;

    protected static ?int $navigationSort = 2;

    /** @return array<int, Component> */
    public static function components(): array
    {
        return [
            Select::make('work_group_id')
                ->label('المجموعة')
                ->options(fn (): array => WorkGroup::query()->orderBy('name')->pluck('name', 'id')->all())
                ->required()
                ->unique(table: CallSignSequence::class, column: 'work_group_id', ignoreRecord: true),
            Repeater::make('items')
                ->label('الترتيب (يتدوّر بالترتيب مع كل نوبة فعلية)')
                ->schema([
                    Select::make('call_sign_id')
                        ->label('النداء')
                        ->options(fn (): array => CallSign::query()->where('is_active', true)->orderBy('sort_order')->pluck('code', 'id')->all())
                        ->required(),
                ])
                ->minItems(1)
                ->reorderable()
                ->defaultItems(3),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(CallSignSequence::query()->with(['group', 'items.callSign']))
            ->columns([
                TextColumn::make('group.name')->label('المجموعة')->weight('semibold'),
                TextColumn::make('order')
                    ->label('الترتيب')
                    ->state(fn (CallSignSequence $record): string => $record->items
                        ->map(fn (CallSignSequenceItem $item): string => $item->callSign->code)
                        ->implode(' ← ')),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->schema(self::components())
                    ->fillForm(fn (CallSignSequence $record): array => [
                        'work_group_id' => $record->work_group_id,
                        'items' => $record->items
                            ->map(fn (CallSignSequenceItem $item): array => ['call_sign_id' => $item->call_sign_id])
                            ->all(),
                    ])
                    ->using(fn (CallSignSequence $record, array $data): CallSignSequence => self::save($record, $data)),
            ]);
    }

    /**
     * Replaces the group's order in one transaction. Positions follow the order of the form.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(?CallSignSequence $sequence, array $data): CallSignSequence
    {
        return DB::transaction(function () use ($sequence, $data): CallSignSequence {
            $sequence ??= new CallSignSequence;
            $sequence->fill(['work_group_id' => $data['work_group_id']])->save();

            $sequence->items()->delete();

            foreach (array_values($data['items'] ?? []) as $index => $item) {
                $sequence->items()->create([
                    'call_sign_id' => $item['call_sign_id'],
                    'position' => $index + 1,
                ]);
            }

            return $sequence;
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCallSignSequences::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('callsigns.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('callsigns.manage') ?? false;
    }
}
