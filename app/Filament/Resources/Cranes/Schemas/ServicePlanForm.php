<?php

namespace App\Filament\Resources\Cranes\Schemas;

use App\Models\ServiceTemplate;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;

class ServicePlanForm
{
    /**
     * The fields of one service plan. Picking a ready template fills the name and cycle, which can still be changed.
     *
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            Select::make('service_template_id')
                ->label('من قالب جاهز (اختياري)')
                ->options(fn (): array => ServiceTemplate::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->live()
                ->afterStateUpdated(function (?int $state, Set $set): void {
                    $template = ServiceTemplate::query()->find($state);

                    if ($template === null) {
                        return;
                    }

                    $set('name', $template->name);
                    $set('interval_days', $template->interval_days);
                    $set('interval_km', $template->interval_km);
                }),
            TextInput::make('name')
                ->label('اسم السيرفس')
                ->placeholder('مثال: تغيير زيت المحرك')
                ->required()
                ->maxLength(120)
                ->columnSpanFull(),
            TextInput::make('interval_days')
                ->label('يتكرر كل (أيام)')
                ->numeric()
                ->minValue(1)
                ->requiredWithout('interval_km'),
            TextInput::make('interval_km')
                ->label('أو كل (كم)')
                ->numeric()
                ->minValue(1)
                ->requiredWithout('interval_days'),
            DatePicker::make('last_service_date')
                ->label('آخر مرة تم فيها (للبداية فقط)')
                ->native(false),
            TextInput::make('last_service_km')
                ->label('عداد آخر مرة (للبداية فقط)')
                ->numeric()
                ->minValue(0),
        ];
    }
}
