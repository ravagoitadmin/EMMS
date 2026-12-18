<?php

namespace App\Providers\Filament;

use App\Filament\Helper\ChangePassword;
use App\Filament\Helper\CustomLogin;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Equipment\Resources\AssetTags\AssetTagResource;
use App\Filament\Resources\Equipment\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Http\Controllers\PwaManifestController;
use App\Http\Middleware\EnsureUserStillHasRole;
use App\Http\Middleware\TrackUserActivity;
use App\Models\SiteSetting;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Enums\GlobalSearchPosition;
use Filament\FontProviders\GoogleFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;
use SolutionForest\FilamentSimpleLightBox\SimpleLightBoxPlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            ->spa()
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->passwordReset()
            ->profile(ChangePassword::class)
            ->globalSearch(position: GlobalSearchPosition::Sidebar)
            // ->spa(hasPrefetching: true)
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                function () {
                    $font = rescue(
                        fn () => SiteSetting::instance()->site_font_family ?? 'Inter',
                        'Inter',
                        report: false
                    );

                    // The name is written raw into <link> and <style>: only allow plain font names.
                    if (! is_string($font) || ! preg_match('/^[A-Za-z0-9 ]{1,50}$/', $font)) {
                        $font = 'Inter';
                    }

                    $encoded = str_replace(' ', '+', $font);

                    $vite = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

                    // Installable app: manifest, browser bar colour, and a service worker that does not cache anything.
                    $themeColor = PwaManifestController::THEME_COLOR;
                    $pwa = '<link rel="manifest" href="/manifest.webmanifest">'
                        ."<meta name=\"theme-color\" content=\"{$themeColor}\">"
                        .'<meta name="mobile-web-app-capable" content="yes">'
                        .'<meta name="apple-mobile-web-app-capable" content="yes">'
                        .'<link rel="apple-touch-icon" href="/pwa/icon-192.png">'
                        .'<script>if ("serviceWorker" in navigator) { window.addEventListener("load", function () { navigator.serviceWorker.register("/sw.js", { scope: "/" }).catch(function () {}); }); }</script>';

                    return new HtmlString(
                        $vite.$pwa.
                            "<link href=\"https://fonts.googleapis.com/css2?family={$encoded}:wght@300;400;500;600;700&display=swap\" rel=\"stylesheet\">
                            <style>
                                body, html { font-family: '{$font}', sans-serif !important; }
                            </style>
                            "
                    );
                }
            )
            ->sidebarCollapsibleOnDesktop()
            // ->collapsibleNavigationGroups(false)
            ->login(CustomLogin::class)
            ->colors(function () {
                try {
                    $settings = SiteSetting::instance();
                    $primaryColor = match ($settings->site_primary_color) {
                        'red' => Color::Red,
                        'orange' => Color::Orange,
                        'amber' => Color::Amber,
                        'yellow' => Color::Yellow,
                        'lime' => Color::Lime,
                        'green' => Color::Green,
                        'emerald' => Color::Emerald,
                        'teal' => Color::Teal,
                        'cyan' => Color::Cyan,
                        'sky' => Color::Sky,
                        'blue' => Color::Blue,
                        'indigo' => Color::Indigo,
                        'violet' => Color::Violet,
                        'purple' => Color::Purple,
                        'fuchsia' => Color::Fuchsia,
                        'pink' => Color::Pink,
                        'rose' => Color::Rose,
                        default => Color::Amber,
                    };
                } catch (\Throwable) {
                    $primaryColor = Color::Amber;
                }

                return [
                    'danger' => Color::Red,
                    'gray' => Color::Zinc,
                    'info' => Color::Blue,
                    'primary' => $primaryColor,
                    'success' => Color::Green,
                    'warning' => Color::Yellow,
                ];
            })
            ->brandName(function () {
                try {
                    return SiteSetting::instance()->site_name;
                } catch (\Throwable) {
                    return 'EMS';
                }
            })
            ->brandLogo(function () {
                $logo = SiteSetting::instance()->site_logo;

                return filled($logo)
                    ? Storage::disk('public')->url($logo)
                    : null;
            })
            // Bigger on the sign-in page. Worked out when the logo is drawn, from the page's own address: after a failed
            // sign-in the page is redrawn through a Livewire update request, whose URL is not /login.
            ->brandLogoHeight(fn (): string => self::isSignInPage() ? '8rem' : '3rem')
            ->favicon(function () {
                try {
                    $favicon = SiteSetting::instance()->site_favicon;

                    return filled($favicon) ? Storage::disk('public')->url($favicon) : null;
                } catch (\Throwable) {
                    return null;
                }
            })
            // ->font(SiteSetting::instance()->site_font_family ?? 'Inter', provider: GoogleFontProvider::class)
            ->maxContentWidth(Width::SevenExtraLarge)
            ->navigationItems([
                NavigationItem::make('Equipment')
                    ->icon(Heroicon::OutlinedTruck)
                    ->url(fn (): string => route('filament.admin.resources.equipment.index'))
                    ->visible(fn (): bool => EquipmentResource::canViewPage('equipment'))
                    ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.equipment.*')),
                NavigationItem::make('Accessories')
                    ->icon(Heroicon::OutlinedCog)
                    ->url(fn (): string => route('filament.admin.resources.accessories.index'))
                    ->visible(fn (): bool => EquipmentResource::canViewPage('accessories'))
                    ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.accessories.*')),
                NavigationItem::make('Service Vehicles')
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->url(fn (): string => route('filament.admin.resources.service-vehicles.index'))
                    ->visible(fn (): bool => EquipmentResource::canViewPage('service-vehicles'))
                    ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.service-vehicles.*')),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->resources([
                EquipmentResource::make('assets')
                    ->slug('assets'),
                EquipmentResource::make('equipment')
                    ->slug('equipment'),
                EquipmentResource::make('accessories')
                    ->slug('accessories'),
                EquipmentResource::make('service-vehicles')
                    ->slug('service-vehicles'),
                WorkOrderResource::make('assets')
                    ->slug('work-orders'),
                WorkOrderResource::make('equipment')
                    ->slug('work-orders'),
                WorkOrderResource::make('accessories')
                    ->slug('work-orders'),
                WorkOrderResource::make('service-vehicles')
                    ->slug('work-orders'),
                AssetTagResource::make('assets')
                    ->slug('tags'),
                AssetTagResource::make('equipment')
                    ->slug('tags'),
                AssetTagResource::make('accessories')
                    ->slug('tags'),
                AssetTagResource::make('service-vehicles')
                    ->slug('tags'),
            ])
            // ->navigationGroups([
            //     NavigationGroup::make()
            //         ->label('Asset Details')
            //         ->collapsed(false),
            // ])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                // AccountWidget::class,
                // FilamentInfoWidget::class,
                DashboardStatsOverview::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                EnsureUserStillHasRole::class,
                // 'throttle:filament',
            ])
            ->renderHook(
                'panels::auth.login.form.after',
                fn () => view('auth.socialite.google')
            )
            // Phones: the main menu links at the bottom of the screen.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.navigation.bottom-bar')
            )
            // Phones: the floating Actions button and swiping between records.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.navigation.record-page-mobile')
            )
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup(function () {
                        // Check if user is logged in to avoid errors on the login page
                        // $user = auth()->user();

                        // if (!$user) {
                        //     return 'Super Admin'; // Default fallback
                        // }

                        // // Count the roles assigned to the current user
                        // $rolesCount = $user->roles()->count();

                        // return $rolesCount === 1
                        //     ? 'Roles and Permissions'
                        //     : 'Super Admin';
                        return 'Super Admin';
                    })
                    ->navigationSort(3)
                    ->gridColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ])
                    ->sectionColumnSpan(1)
                    ->checkboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 4,
                    ])
                    ->resourceCheckboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                    ]),
                SimpleLightBoxPlugin::make(),
            ])
            ->navigationGroups([
                'Equipment',
                'Reports',
                'Super Admin',
            ])
            // Persistent, so the automatic refreshes of an open page (Livewire requests) are seen too: who is online.
            ->authMiddleware([
                Authenticate::class,
                TrackUserActivity::class,
            ], isPersistent: true);
    }

    /**
     * Whether the page being drawn is one of the sign-in pages (sign in, forgot password, reset password), also
     * when it is redrawn by a Livewire update request.
     */
    public static function isSignInPage(): bool
    {
        // For a Livewire update request this is the address of the page it came from, otherwise the request's own.
        $path = trim((string) Livewire::originalPath(), '/');

        return $path === 'login' || $path === 'password-reset' || str_starts_with($path, 'password-reset/');
    }
}
