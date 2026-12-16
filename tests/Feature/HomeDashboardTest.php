<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_the_home_page_groups_the_figures_and_opens_with_the_ones_that_need_a_decision(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        // The figures load after the page, so only the group titles are in the first response. The tire group
        // is hidden here because the test database has no tire site.
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSeeInOrder([
                'يحتاج قرارك الآن',
                'الموظفون والنوبات',
                'حالة الرافعات',
            ])
            ->assertDontSee('مخزون الإطارات');
    }

    public function test_a_group_is_hidden_from_a_user_who_cannot_see_its_figures(): void
    {
        $technician = User::factory()->create(['is_active' => true]);
        $technician->assignRole('technician');

        $this->actingAs($technician)->get('/admin')->assertOk()
            ->assertSee('يحتاج قرارك الآن')
            ->assertSee('حالة الرافعات')
            ->assertDontSee('الموظفون والنوبات');
    }
}
