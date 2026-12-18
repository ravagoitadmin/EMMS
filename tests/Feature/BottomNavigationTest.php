<?php

namespace Tests\Feature;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\RequestorWorkOrders\RequestorWorkOrderResource;
use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Models\AppUser;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * On phones, everyone gets their first four menu links in a bar at the bottom of the screen (managers get the four
 * they use most); the side menu stays.
 */
class BottomNavigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_email')->nullable();
            $table->boolean('is_active')->default(true);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $panel = Filament::getDefaultPanel();
        Filament::setCurrentPanel($panel);
        $panel->boot();

        // A menu of our own, so the test does not depend on every screen's tables. The order is the technician's menu.
        $panel->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder->items([
            NavigationItem::make('Dashboard')->url(Dashboard::getUrl())->icon('heroicon-o-home')->isActiveWhen(fn (): bool => true),
            NavigationItem::make('Work Orders')->url(WorkOrderResource::getUrl())->icon('heroicon-o-wrench'),
            NavigationItem::make('Inspections')->url(MaintenanceInspectionResource::getUrl())->icon('heroicon-o-clipboard')->badge('2'),
            NavigationItem::make('Member')->url('/member-link')->icon('heroicon-o-users'),
            NavigationItem::make('Equipment')->url('/equipment-link')->icon('heroicon-o-truck'),
            NavigationItem::make('Arrival Reports')->url(ArrivalReportResource::getUrl())->icon('heroicon-o-inbox'),
        ]));
    }

    public function test_every_role_gets_the_first_four_menu_links_at_the_bottom(): void
    {
        foreach (['technician', 'requestor', 'super_admin', 'asset_admin', 'asset_manager', 'execom', 'verifier'] as $role) {
            $this->actingAs($this->userWithRole($role));

            $bar = $this->bar();

            $this->assertSame(['Dashboard', 'Work Orders', 'Inspections', 'Member'], $this->labels($bar), $role);
            $this->assertSame(1, substr_count($bar, 'aria-current="page"'), $role);
        }
    }

    public function test_a_manager_gets_their_own_four_links_even_when_they_are_further_down_the_menu(): void
    {
        $this->actingAs($this->userWithRole('manager'));

        $bar = $this->bar();

        $this->assertSame(['Dashboard', 'Work Orders', 'Inspections', 'Arrival Reports'], $this->labels($bar));
        $this->assertStringNotContainsString('/equipment-link', $bar);
    }

    public function test_the_side_menu_is_gone_on_phones_when_the_bar_already_holds_every_link(): void
    {
        Filament::getCurrentPanel()->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder->items(
            collect(['One', 'Two', 'Three', 'Four'])->map(fn (string $label): NavigationItem => NavigationItem::make($label)->url("/{$label}")->icon('heroicon-o-home'))->all()
        ));
        $this->actingAs($this->userWithRole('technician'));

        $page = (string) FilamentView::renderHook(PanelsRenderHook::BODY_END);

        $this->assertStringContainsString('.fi-topbar-open-sidebar-btn', $page);
        $this->assertStringContainsString('.fi-main-sidebar', $page);
    }

    public function test_the_side_menu_stays_when_there_are_links_the_bar_cannot_hold(): void
    {
        $this->actingAs($this->userWithRole('technician'));

        $page = (string) FilamentView::renderHook(PanelsRenderHook::BODY_END);

        $this->assertStringNotContainsString('.fi-topbar-open-sidebar-btn', $page);
        $this->assertStringNotContainsString('.fi-main-sidebar', $page);
    }

    public function test_there_is_no_bottom_bar_before_signing_in(): void
    {
        $this->assertStringNotContainsString('ems-bottom-bar', (string) FilamentView::renderHook(PanelsRenderHook::BODY_END));
    }

    public function test_the_menu_says_work_orders_and_inspections(): void
    {
        $this->actingAs($this->userWithRole('technician'));

        $this->assertSame('Work Orders', TechnicianWorkOrderResource::getNavigationLabel());
        $this->assertSame('Work Orders', RequestorWorkOrderResource::getNavigationLabel());
        $this->assertSame('Work Orders', WorkOrderResource::getNavigationLabel());
        $this->assertSame('Inspections', MaintenanceInspectionResource::getNavigationLabel());
    }

    /** The bottom bar's own markup, out of everything added at the end of the page. */
    private function bar(): string
    {
        $page = (string) FilamentView::renderHook(PanelsRenderHook::BODY_END);

        $this->assertMatchesRegularExpression('~<nav class="ems-bottom-bar".*?</nav>~s', $page);
        preg_match('~<nav class="ems-bottom-bar".*?</nav>~s', $page, $found);

        return $found[0];
    }

    /**
     * @return list<string>
     */
    private function labels(string $bar): array
    {
        preg_match_all('~<span class="ems-bottom-bar-label">(.*?)</span>~', $bar, $found);

        return $found[1];
    }

    private function userWithRole(string $role): AppUser
    {
        $user = AppUser::query()->forceCreate(['user_email' => "{$role}@example.com"]);
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }
}
