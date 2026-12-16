<?php

namespace Tests\Feature;

use App\Enums\AdminNavigation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_every_admin_menu_item_except_the_dashboard_belongs_to_a_group(): void
    {
        $panel = Filament::getPanel('admin');

        $ungrouped = collect([...$panel->getResources(), ...$panel->getPages()])
            ->reject(fn (string $item): bool => is_a($item, Dashboard::class, true))
            ->filter(fn (string $item): bool => $item::getNavigationGroup() === null)
            ->values()
            ->all();

        $this->assertSame([], $ungrouped);
    }

    public function test_the_sidebar_shows_every_group_to_an_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $html = $this->actingAs($admin)->get('/admin')->assertOk()->getContent();

        $missing = collect(AdminNavigation::cases())
            ->map(fn (AdminNavigation $group): string => $group->getLabel())
            ->reject(fn (string $label): bool => str_contains($html, $label))
            ->values()
            ->all();

        $this->assertSame([], $missing);
    }

    public function test_every_sidebar_group_can_be_collapsed_and_starts_collapsed(): void
    {
        foreach (AdminNavigation::cases() as $group) {
            $this->assertTrue($group->isCollapsible(), $group->value);
            $this->assertTrue($group->isCollapsed(), $group->value);
        }
    }
}
