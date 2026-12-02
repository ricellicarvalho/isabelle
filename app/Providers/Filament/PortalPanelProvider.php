<?php

namespace App\Providers\Filament;

use App\Filament\Portal\Pages\Dashboard;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PortalPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->id('portal')
            ->path(config('panels.portal_domain') ? '' : 'portal')
            ->authGuard('portal')
            ->login(\App\Filament\Portal\Pages\Auth\Login::class)
            ->brandName('Portal do Cliente')
            ->brandLogo(fn () => view('filament.brand-logo'))
            ->brandLogoHeight('3.5rem')
            ->favicon(asset('images/logo.png'))
            ->font('Kode Mono')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->navigationGroups([
                NavigationGroup::make('Contratos')
                    ->icon('heroicon-o-document-text')
                    ->collapsed(),
                NavigationGroup::make('Documentos')
                    ->icon('heroicon-o-folder-open')
                    ->collapsed(),
                NavigationGroup::make('Financeiro')
                    ->icon('heroicon-o-banknotes')
                    ->collapsible(false),
            ])
            ->navigationItems([
                NavigationItem::make('Avaliações')
                    ->icon('heroicon-o-chat-bubble-bottom-center-text')
                    ->url(fn (): string => route('public.surveys.index'))
                    ->openUrlInNewTab()
                    ->sort(1),
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString(<<<'HTML'
                <style>
                .fi-sidebar-group-label {
                    font-weight: 900 !important;
                    color: rgb(17 24 39) !important;
                }
                .dark .fi-sidebar-group-label {
                    color: rgb(243 244 246) !important;
                }
                .fi-sidebar-group-btn .fi-icon {
                    color: rgb(55 65 81) !important;
                }
                .dark .fi-sidebar-group-btn .fi-icon {
                    color: rgb(209 213 219) !important;
                }

                /* Mantém Soluções no mesmo ritmo visual dos grupos do menu. */
                .fi-sidebar-item:has(a[href$="/solucoes"]) {
                    margin-top: 1rem !important;
                }
                .fi-sidebar-item a[href$="/solucoes"] .fi-icon {
                    color: rgb(55 65 81) !important;
                    fill: none !important;
                }
                .fi-sidebar-item a[href$="/solucoes"] .fi-sidebar-item-label {
                    font-weight: 900 !important;
                }
                .dark .fi-sidebar-item a[href$="/solucoes"] .fi-icon {
                    color: rgb(209 213 219) !important;
                }

                .fi-sidebar-item:has(a[href$="/avaliacoes"]) {
                    margin-top: 1rem !important;
                }
                .fi-sidebar-item a[href$="/avaliacoes"] .fi-icon {
                    color: rgb(55 65 81) !important;
                    stroke-width: 2.5 !important;
                }
                .fi-sidebar-item a[href$="/avaliacoes"] .fi-sidebar-item-label {
                    font-weight: 900 !important;
                }
                .dark .fi-sidebar-item a[href$="/avaliacoes"] .fi-icon {
                    color: rgb(209 213 219) !important;
                }

                /* ── Login card: borda amber destacada + correção mobile ── */
                .fi-simple-main {
                    border-radius: 0.75rem !important;
                    border: 1.5px solid rgba(245, 158, 11, 0.45) !important;
                    box-shadow: 0 8px 32px rgba(245, 158, 11, 0.14), 0 2px 8px rgba(0,0,0,0.06) !important;
                    margin-left: 1rem !important;
                    margin-right: 1rem !important;
                }
                @media (min-width: 640px) {
                    .fi-simple-main {
                        margin-left: 0 !important;
                        margin-right: 0 !important;
                    }
                }
                </style>
                <script>localStorage.removeItem('collapsedGroups');</script>
                HTML)
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString(view('filament.portal.styles.solutions')->render())
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): HtmlString => new HtmlString(view('filament.portal.partials.client-switcher')->render())
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): HtmlString => new HtmlString(<<<'HTML'
                <script>
                document.addEventListener('alpine:initialized', () => {
                    const store = window.Alpine?.store('sidebar');
                    if (!store) return;
                    const original = store.toggleCollapsedGroup.bind(store);
                    store.toggleCollapsedGroup = function (group) {
                        if (this.collapsedGroups.includes(group)) {
                            document.querySelectorAll('[data-group-label]').forEach(el => {
                                const label = el.dataset.groupLabel;
                                if (!label) return; // nunca colapsa o grupo sem label (Dashboard)
                                if (label !== group && !this.collapsedGroups.includes(label)) {
                                    this.collapseGroup(label);
                                }
                            });
                        }
                        original(group);
                    };
                });
                </script>
                HTML)
            )
            ->discoverResources(in: app_path('Filament/Portal/Resources'), for: 'App\Filament\Portal\Resources')
            ->discoverPages(in: app_path('Filament/Portal/Pages'), for: 'App\Filament\Portal\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Portal/Widgets'), for: 'App\Filament\Portal\Widgets')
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
                \App\Http\Middleware\EnsurePortalClient::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);

        // Vincula o painel Portal ao subdomínio quando configurado em produção.
        // Usar config() (não env()) pois env() retorna null após config:cache.
        if ($domain = config('panels.portal_domain')) {
            $panel->domain($domain);
        }

        return $panel;
    }
}
