<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;

final class SuperAdminNavigation
{
    /** Keep the active group open through filters, pagination and configured detail routes. */
    public static function currentLink(array $items, array $groups): ?string
    {
        $request = request();
        foreach ($groups as [, $links]) {
            foreach ($links as $href) {
                if (explode('?', $href, 2)[0] !== $request->url()) {
                    continue;
                }

                parse_str(parse_url($href, PHP_URL_QUERY) ?? '', $required);
                if (array_intersect_key($request->query(), $required) == $required) {
                    return $href;
                }
            }
        }

        foreach ($items as $item) {
            if (in_array(Route::currentRouteName(), (array) $item->slug, true)) {
                return url($item->url);
            }
        }

        return null;
    }

    /** Shared by the dashboard and both authenticated Super Admin menus. */
    public static function groups(array $items): array
    {
        $menu = collect($items)->keyBy('name');
        $link = static function (string $name) use ($menu): ?string {
            $item = $menu->get($name);
            if (!$item || (($item->localOnly ?? false) && !app()->environment('local'))) {
                return null;
            }

            return url($item->url);
        };
        $tab = static fn (string $tab) => route('backend.superadmin.workspace', ['tab' => $tab]);

        $groups = [
            'People' => ['users', [
                'Users' => $link('Users'),
                'Players' => $link('Players'),
                'Profile reviews' => $tab('players'),
                'Duplicate players' => route('superadmin.player-duplicates.index'),
                'Player numbers' => route('superadmin.player-numbers.index'),
            ]],
            'Tennis operations' => ['calendar-event', [
                'Events' => route('backend.dashboard').'#tab-events',
                'Series' => $link('Series'),
                'Leagues' => $link('League'),
                'Calendar regions' => route('superadmin.calendar-regions.index'),
                'Photos' => $link('Photos'),
            ]],
            'Finance' => ['report-money', [
                'Finance dashboard' => route('superadmin.finances'),
                'Review bank refunds' => route('admin.refunds.bank.index'),
                'Bulk refund processing' => route('admin.registration.refunds.bank.index'),
                'Refund history' => route('backend.superadmin.workspace', [
                    'tab' => 'withdrawals',
                    'withdrawal_tab' => 'completed',
                ]),
                'Wallets' => $tab('wallets'),
                'Account statements' => $link('User account statements'),
                'PayFast checkout recovery' => $link('PayFast checkout recovery'),
            ]],
            'Ratings & Player Plus' => ['star', [
                'Player ratings' => $link('Player ratings'),
                'Manage Player Plus' => route('superadmin.player-plus.manage.index'),
                'Payment reviews' => route('superadmin.player-plus.index'),
                'Player Plus preview' => $link('Player Plus preview'),
            ]],
            'Communications' => ['mail', [
                'Email issues' => route('backend.email-issues'),
                'Mail history' => route('backend.superadmin.mail-history'),
                'CTR marketing' => $link('CTR marketing'),
                'Instagram' => route('superadmin.marketing.instagram.index'),
            ]],
            'Governance' => ['scale', [
                'Agreements' => $link('Agreements'),
                'Disciplinary cases' => route('backend.disciplinary.cases.index'),
                'Disciplinary log' => route('backend.disciplinary.index'),
                'Audit trail' => route('superadmin.audit.index'),
            ]],
            'System' => ['adjustments', [
                'Site Settings' => $link('Site Settings'),
                'Pricing, fees & content' => route('settings.index'),
                'Platform health' => route('platform.health'),
                'API connections' => $link('API Connections'),
                'Workspace overview' => $tab('overview'),
            ]],
        ];

        if ($menu->has('Engine Debug') && !app()->environment('production') && Route::has('engine.debug')) {
            $groups['System'][1]['Engine Debug'] = $link('Engine Debug');
        }

        foreach ($groups as $title => [$icon, $links]) {
            $groups[$title] = [$icon, array_filter($links)];
        }

        return $groups;
    }
}
