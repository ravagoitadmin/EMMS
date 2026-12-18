{{-- Phones: the main menu links within thumb reach. The side menu stays only if it has more links than these. --}}
@auth
    @php
        $menu = collect(\Filament\Facades\Filament::getNavigation())
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn ($item) => $item->isVisible())
            ->values();

        // Managers: these four, wherever they sit in the menu. Everyone else: the first four of their menu.
        $items = auth()->user()->hasRole('manager')
            ? collect([
                \Filament\Pages\Dashboard::getUrl(),
                \App\Filament\Resources\WorkOrders\WorkOrderResource::getUrl(),
                \App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource::getUrl(),
                \App\Filament\Resources\ArrivalReports\ArrivalReportResource::getUrl(),
            ])->map(fn (string $url) => $menu->first(fn ($item) => $item->getUrl() === $url))->filter()
            : $menu->take(4);

        $holdsEveryLink = $items->count() === $menu->count();
    @endphp

    <nav class="ems-bottom-bar" aria-label="Quick links">
        @foreach ($items as $item)
            @php($active = $item->isActive())

            <a {{ \Filament\Support\generate_href_html($item->getUrl()) }} @class(['ems-bottom-bar-link', 'is-active' => $active]) @if ($active) aria-current="page" @endif>
                <span class="ems-bottom-bar-icon">
                    @if ($icon = ($active ? $item->getActiveIcon() : null) ?? $item->getIcon())
                        <x-filament::icon :icon="$icon" />
                    @endif

                    @if (filled($badge = $item->getBadge()))
                        <span class="ems-bottom-bar-badge">{{ $badge }}</span>
                    @endif
                </span>
                <span class="ems-bottom-bar-label">{{ $item->getLabel() }}</span>
            </a>
        @endforeach
    </nav>

    <style>
        .ems-bottom-bar { display: none; }

        @media (max-width: 1023px) {
            @if ($holdsEveryLink)
                /* Every menu link is already in the bar, so the side menu and its button are not needed. */
                .fi-main-sidebar, .fi-sidebar-close-overlay, .fi-topbar-open-sidebar-btn, .fi-topbar-close-sidebar-btn { display: none !important; }
            @endif

            /* Room under the page, so the bar never covers the last row or button. */
            body { padding-bottom: calc(4rem + env(safe-area-inset-bottom)); }

            /* Below the open side menu and pop-up windows, which should cover it. */
            .ems-bottom-bar {
                position: fixed; inset-inline: 0; bottom: 0; z-index: 20; display: flex;
                padding-bottom: env(safe-area-inset-bottom);
                background: #fff; border-top: 1px solid var(--gray-200);
            }

            .ems-bottom-bar-link {
                flex: 1; min-width: 0; min-height: 4rem; display: flex; flex-direction: column;
                align-items: center; justify-content: center; gap: 0.25rem;
                font-size: 0.7rem; text-align: center; text-decoration: none; color: var(--gray-500);
            }

            .ems-bottom-bar-link.is-active { color: var(--primary-600); font-weight: 600; }
            .ems-bottom-bar-label { max-width: 100%; padding: 0 0.125rem; line-height: 1.15; }
            .ems-bottom-bar-icon { position: relative; display: flex; }
            .ems-bottom-bar-icon svg { width: 1.5rem; height: 1.5rem; }

            .ems-bottom-bar-badge {
                position: absolute; top: -0.375rem; inset-inline-start: 1rem; min-width: 1.1rem; padding: 0 0.3rem;
                border-radius: 999px; background: var(--primary-600); color: #fff;
                font-size: 0.65rem; line-height: 1.1rem; font-weight: 600;
            }

            .dark .ems-bottom-bar { background: var(--gray-900); border-color: var(--gray-700); }
            .dark .ems-bottom-bar-link { color: var(--gray-400); }
            .dark .ems-bottom-bar-link.is-active { color: var(--primary-400); }
        }
    </style>
@endauth
