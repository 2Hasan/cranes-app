<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\CallSigns\CallSignResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Rosters\RosterResource;
use App\Filament\Resources\WorkGroups\WorkGroupResource;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\GroupPattern;
use App\Models\RosterVersion;
use App\Models\WorkGroup;
use Filament\Widgets\Widget;

/**
 * The first-run checklist on the dashboard. It stays until the required steps are done, then hides itself.
 */
class SetupChecklist extends Widget
{
    protected static ?int $sort = -2;

    protected string $view = 'filament.widgets.setup-checklist';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        if (! (auth()->user()?->can('rosters.manage') ?? false)) {
            return false;
        }

        return collect(self::steps())->contains(fn (array $step): bool => $step['required'] && ! $step['done']);
    }

    /**
     * @return list<array{label: string, hint: string, url: string, done: bool, required: bool}>
     */
    public static function steps(): array
    {
        return [
            [
                'label' => 'إنشاء المجموعات',
                'hint' => 'المجموعة فريق له جدول واحد، وكل جدول يُولَّد لمجموعة.',
                'url' => WorkGroupResource::getUrl(),
                'done' => WorkGroup::query()->exists(),
                'required' => true,
            ],
            [
                'label' => 'إضافة موظفي النوبات',
                'hint' => 'من صفحة موظفي النوبات، بزر إضافة موظف أو استيراد Excel.',
                'url' => EmployeeResource::getUrl(),
                'done' => Employee::query()->shift()->exists(),
                'required' => true,
            ],
            [
                'label' => 'تعيين الموظفين للمجموعات',
                'hint' => 'من نموذج الموظف، في حقل المجموعة.',
                'url' => EmployeeResource::getUrl(),
                'done' => EmployeeGroupAssignment::query()->exists(),
                'required' => true,
            ],
            [
                'label' => 'تعيين نمط دوام لكل مجموعة',
                'hint' => 'من زر «نمط الدوام» في صف المجموعة.',
                'url' => WorkGroupResource::getUrl(),
                'done' => GroupPattern::query()->exists(),
                'required' => true,
            ],
            [
                'label' => 'توليد الجدول واعتماده',
                'hint' => 'اختر المجموعة والفترة، ثم راجع الجدول واعتمده.',
                'url' => RosterResource::getUrl(),
                'done' => RosterVersion::query()->where('status', RosterVersion::STATUS_APPROVED)->exists(),
                'required' => true,
            ],
            [
                'label' => 'إضافة أسماء النداء',
                'hint' => 'تُوزَّع على الموظفين حسب تسلسل كل مجموعة. أضفها متى تحتاجها.',
                'url' => CallSignResource::getUrl(),
                'done' => CallSign::query()->exists(),
                'required' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['steps' => self::steps()];
    }
}
