<?php

namespace Tests\Feature;

use App\Enums\FaultStatus;
use App\Filament\Resources\Cranes\CraneResource;
use App\Filament\Resources\Cranes\Pages\ListCranes;
use App\Filament\Resources\Cranes\Pages\ViewCrane;
use App\Models\Crane;
use App\Models\Fault;
use App\Models\Site;
use App\Models\User;
use App\Services\ServiceSchedule;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\DeleteAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CraneLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_crane_frees_its_code_for_a_new_crane(): void
    {
        $site = Site::factory()->create();
        $old = Crane::factory()->create(['code' => 'R-9', 'site_id' => $site->getKey()]);

        $old->delete();

        $new = Crane::factory()->create(['code' => 'R-9', 'site_id' => $site->getKey()]);

        $this->assertSame('R-9', $new->code);
        $this->assertSoftDeleted('cranes', ['id' => $old->getKey()]);
        $this->assertNotSame('R-9', Crane::withTrashed()->findOrFail($old->getKey())->code);
    }

    public function test_the_summary_shows_remaining_days_and_kilometres(): void
    {
        $site = Site::factory()->create();
        $crane = Crane::factory()->create([
            'site_id' => $site->getKey(),
            'current_km' => 7082,
            'last_service_date' => now()->subDays(100)->toDateString(),
            'service_interval_days' => 90,
            'last_service_km' => 1000,
            'service_interval_km' => 5000,
        ]);

        $schedule = app(ServiceSchedule::class)->for($crane);

        $this->assertSame(ServiceSchedule::STATE_LATE, $schedule['state']);
        $this->assertSame('متأخرة 10 أيام · تجاوزت 1,082 كم', app(ServiceSchedule::class)->summary($schedule));
    }

    public function test_a_card_is_one_link_that_opens_the_faults_when_there_are_open_ones(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $sound = Crane::factory()->create();
        $faulty = Crane::factory()->create();
        Fault::factory()->create(['crane_id' => $faulty->getKey(), 'status' => FaultStatus::Open]);

        $page = Livewire::actingAs($admin)->test(ListCranes::class)->assertSee('عطل واحد مفتوح')->assertDontSeeHtml('fi-ta-col-has-column-url');
        $records = $page->instance()->getTableRecords()->keyBy(fn (Crane $crane): int => $crane->getKey());
        $link = fn (Crane $crane): string => $page->instance()->getTable()->getRecordUrl($records[$crane->getKey()]);

        $this->assertSame(CraneResource::getUrl('view', ['record' => $sound]), $link($sound));
        $this->assertSame(CraneResource::getUrl('view', ['record' => $faulty, 'relation' => 1]), $link($faulty));
    }

    public function test_the_page_of_a_crane_is_titled_with_its_number(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $crane = Crane::factory()->create(['code' => 'R-354']);

        $page = Livewire::actingAs($admin)->test(ViewCrane::class, ['record' => $crane->getKey()]);

        $this->assertSame('الرافعة R-354', $page->instance()->getTitle());
        $page->callAction(DeleteAction::class);
        $this->assertSoftDeleted($crane);
    }

    public function test_the_summary_is_a_plain_message_without_a_service_cycle(): void
    {
        $crane = Crane::factory()->create(['service_interval_days' => null, 'service_interval_km' => null]);

        $this->assertSame('لم تُحدد دورة الصيانة', app(ServiceSchedule::class)->summary(app(ServiceSchedule::class)->for($crane)));
    }
}
