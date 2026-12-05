<?php

namespace App\Filament\Resources\ServiceTemplates;

use App\Filament\Resources\ServiceTemplates\Pages\ManageServiceTemplates;
use App\Models\ServiceTemplate;
use App\Services\ServiceSchedule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ServiceTemplateResource extends Resource
{
    protected static ?string $model = ServiceTemplate::class;

    protected static ?string $modelLabel = 'قالب سيرفس';

    protected static ?string $pluralModelLabel = 'قوالب السيرفس';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('اسم القالب')
                ->placeholder('مثال: تغيير زيت المحرك')
                ->required()
                ->maxLength(120)
                ->unique(ignoreRecord: true)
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
            Textarea::make('notes')
                ->label('ما الذي يتم عمله')
                ->helperText('وصف مختصر لما يتم عمله في هذه الصيانة، للتوضيح لمن يسجلها.')
                ->rows(3)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('القالب')
                    ->weight('semibold')
                    ->searchable(),
                TextColumn::make('interval')
                    ->label('الدورة')
                    ->state(fn (ServiceTemplate $record): string => app(ServiceSchedule::class)->intervalText(
                        $record->interval_days,
                        $record->interval_km,
                    ))
                    ->color('gray')
                    ->size('sm'),
                TextColumn::make('service_plans_count')
                    ->label('مستخدم في')
                    ->counts('servicePlans')
                    ->suffix(' سيرفس')
                    ->color('gray')
                    ->size('sm'),
            ])
            ->defaultSort('name')
            ->emptyStateHeading('لا توجد قوالب')
            ->emptyStateDescription('أضف قوالب السيرفس الجاهزة، وتقدر تختارها عند إضافة سيرفس لأي رافعة.')
            ->recordActions([
                EditAction::make()
                    ->modalHeading('تعديل القالب')
                    ->modalSubmitActionLabel('حفظ'),
                DeleteAction::make()
                    ->label('حذف')
                    ->modalDescription('القالب يُحذف فقط. السيرفس التي أُضيفت منه على الرافعات تبقى كما هي.')
                    ->successNotificationTitle('تم حذف القالب'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageServiceTemplates::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('crane.manage') ?? false;
    }
}
