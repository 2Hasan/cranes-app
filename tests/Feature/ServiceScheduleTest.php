<?php

namespace Tests\Feature;

use App\Enums\MaintenanceType;
use App\Models\Crane;
use App\Models\MaintenanceRecord;
use App\Models\ServicePlan;
use App\Services\ServiceSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ServiceScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-07 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_is_late_when_the_due_date_has_passed(): void
    {
        $crane = Crane::factory()->create();
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => 90,
            'interval_km' => null,
            'last_service_date' => '2026-07-01',
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame(ServiceSchedule::STATE_LATE, $urgent['state']);
        $this->assertSame('2026-09-29', $urgent['next_date']);
        $this->assertLessThan(0, $urgent['days_left']);
    }

    public function test_it_is_soon_when_the_due_date_is_within_two_weeks(): void
    {
        $crane = Crane::factory()->create();
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => 90,
            'interval_km' => null,
            'last_service_date' => '2026-08-20',
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame(ServiceSchedule::STATE_SOON, $urgent['state']);
        $this->assertSame('2026-11-18', $urgent['next_date']);
        $this->assertSame(11, $urgent['days_left']);
    }

    public function test_it_is_late_when_the_km_limit_is_exceeded(): void
    {
        $crane = Crane::factory()->create(['current_km' => 15500]);
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => null,
            'interval_km' => 5000,
            'last_service_km' => 10000,
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame(ServiceSchedule::STATE_LATE, $urgent['state']);
        $this->assertSame(15000, $urgent['next_km']);
        $this->assertSame(-500, $urgent['km_left']);
    }

    public function test_the_latest_periodic_record_replaces_the_initial_baseline(): void
    {
        $crane = Crane::factory()->create(['current_km' => 21000]);
        $plan = ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => null,
            'interval_km' => 5000,
            'last_service_km' => 10000,
        ]);

        MaintenanceRecord::factory()->create([
            'crane_id' => $crane->getKey(),
            'service_plan_id' => $plan->getKey(),
            'type' => MaintenanceType::Periodic,
            'performed_on' => '2026-11-01',
            'km' => 20000,
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame(25000, $urgent['next_km']);
        $this->assertSame(4000, $urgent['km_left']);
        $this->assertSame(ServiceSchedule::STATE_OK, $urgent['state']);
    }

    public function test_repair_records_do_not_reset_the_service_schedule(): void
    {
        $crane = Crane::factory()->create(['current_km' => 12000]);
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => null,
            'interval_km' => 5000,
            'last_service_km' => 10000,
        ]);

        MaintenanceRecord::factory()->repair()->create([
            'crane_id' => $crane->getKey(),
            'performed_on' => '2026-11-06',
            'km' => 11900,
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame(15000, $urgent['next_km']);
    }

    public function test_each_plan_keeps_its_own_cycle_and_the_most_urgent_one_is_reported(): void
    {
        $crane = Crane::factory()->create(['current_km' => 5000]);
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'name' => 'تغيير الزيت',
            'interval_days' => null,
            'interval_km' => 250,
            'last_service_km' => 0,
        ]);
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'name' => 'فحص الفرامل',
            'interval_days' => null,
            'interval_km' => 10000,
            'last_service_km' => 0,
        ]);

        $schedule = app(ServiceSchedule::class)->for($crane);

        $this->assertCount(2, $schedule['plans']);
        $this->assertSame(ServiceSchedule::STATE_LATE, $schedule['state']);
        $this->assertSame('تغيير الزيت', $schedule['urgent']['name']);
        $this->assertSame(ServiceSchedule::STATE_OK, $schedule['plans'][1]['state']);
    }

    public function test_a_crane_without_plans_has_no_state(): void
    {
        $crane = Crane::factory()->create();

        $schedule = app(ServiceSchedule::class)->for($crane);

        $this->assertSame(ServiceSchedule::STATE_NONE, $schedule['state']);
        $this->assertSame([], $schedule['plans']);
        $this->assertNull($schedule['urgent']);
    }

    public function test_the_summary_is_a_plain_message_for_a_plan_without_a_cycle(): void
    {
        $crane = Crane::factory()->create();
        ServicePlan::factory()->create([
            'crane_id' => $crane->getKey(),
            'interval_days' => null,
            'interval_km' => null,
            'last_service_date' => null,
            'last_service_km' => null,
        ]);

        $urgent = app(ServiceSchedule::class)->for($crane)['urgent'];

        $this->assertSame('لم تُحدد دورة الصيانة', app(ServiceSchedule::class)->summary($urgent));
    }
}
