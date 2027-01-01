<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

class PostLoginDestination
{
    private const EXPLICIT_SESSION_KEY = 'auth.post_login_redirect';

    public function captureExplicit(Request $request): void
    {
        if (! $request->has('redirect')) {
            if ($request->isMethod('GET') && $request->routeIs('login')
                && ! $request->session()->has('url.intended')) {
                $previous = $request->headers->get('referer') ?: $request->session()->previousUrl();
                $path = $this->localPath($request, $previous);
                if ($this->isAllowedDestination($path)) {
                    $request->session()->put(self::EXPLICIT_SESSION_KEY, $path);
                }
            }

            return;
        }

        $redirect = (string) $request->input('redirect', '');

        if ($this->isSafeLocalPath($redirect)) {
            $request->session()->put(self::EXPLICIT_SESSION_KEY, $redirect);
        } else {
            $request->session()->forget(self::EXPLICIT_SESSION_KEY);
        }
    }

    public function resolve(Request $request, ?User $user = null): string
    {
        $explicit = $request->filled('redirect')
            ? (string) $request->input('redirect')
            : (string) $request->session()->pull(self::EXPLICIT_SESSION_KEY, '');

        // Never leave an old explicit or intended destination behind after a
        // completed login decision, regardless of which destination wins.
        $request->session()->forget(self::EXPLICIT_SESSION_KEY);
        $intended = $this->localPath($request, (string) $request->session()->pull('url.intended', ''));

        if ($this->isAllowedDestination($explicit)) {
            return $explicit;
        }

        if ($this->isAllowedDestination($intended)) {
            return $intended;
        }

        $user ??= $request->user();

        if ($user && ($user->hasRole('super-user') || $user->adminEvents()->exists())) {
            return route('backend.dashboard');
        }

        return '/';
    }

    private function localPath(Request $request, ?string $url): string
    {
        if ($this->isSafeLocalPath($url)) {
            return $url;
        }

        $parts = parse_url($url ?? '');
        $origin = parse_url($request->getSchemeAndHttpHost());
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['scheme']) !== strtolower($origin['scheme'])
            || strtolower($parts['host']) !== strtolower($origin['host'])
            || ($parts['port'] ?? null) !== ($origin['port'] ?? null)) {
            return '';
        }

        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return $this->isSafeLocalPath($path) ? $path : '';
    }

    public function isSafeLocalPath(?string $path): bool
    {
        if (! is_string($path) || $path === '' || ! str_starts_with($path, '/')) {
            return false;
        }

        if (preg_match('/%(?:2f|5c|0d|0a|00)/i', $path)) {
            return false;
        }

        $decoded = $path;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        if (! str_starts_with($decoded, '/')
            || str_starts_with($decoded, '//')
            || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $decoded)) {
            return false;
        }

        $parts = parse_url($decoded);

        return $parts !== false
            && ! isset($parts['scheme'])
            && ! isset($parts['host'])
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    public function isAllowedDestination(?string $path): bool
    {
        if (! $this->isSafeLocalPath($path)) {
            return false;
        }

        try {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
        } catch (Throwable) {
            return false;
        }

        return in_array($route->getName(), [
            // Reviewed navigation pages only. Some legacy GET endpoints perform
            // mutations, so neither an auth gate nor GET alone makes a safe return.
            'home',
            'my.tennis',
            'events.index',
            'events.show',
            'events.results',
            'register.register',
            'camp.nominee.show',
            'camp.nominee.decline.preview',
            'camp.invitation.decline.preview',
            'cavaliers.nominations.decline',
            'frontend.fixtures.index',
            'frontend.fixtures.show',
            'frontend.fixtures.indexRound',
            'frontend.bracket.fixtures',
            'frontend.fixtures.draw',
            'frontend.fixtures.enter-scores',
            'frontend.fixtures.venue',
            'frontend.fixtures.enter-scores.venue',
            'frontend.scoring.workspace',
            'backend.dashboard',
            'player.profiles.pending',
            'player.profile.create',
            'player.profile.edit',
            'player.profile.status',
            'agreements.show',
            'frontend.player.profile',
            'my.tennis.players',
            'my.tennis.rating',
            'my.tennis.player-number.show',
            'my.tennis.record',
            'my.tennis.record.live',
            'my.tennis.pathway',
            'my.tennis.pathway.info',
            'my.tennis.event-history',
            'my.tennis.feature-preview',
            'player-plus.index',
            'player-plus.player',
            'player-plus.terms',
            'player-plus.orders.index',
            'player-plus.orders.show',
            'player-plus.notifications',
            'team-selection.invitations.index',
            'team-selection.invitations.show',
            'masters.invitations.index',
            'masters.invitations.show',
            'interprovincial-trials.invitations.index',
            'interprovincial-trials.invitations.show',
            'eventAdmin.index',
            'event.admin.main',
            'eventAdmin.show',
            'admin.events.overview',
            'admin.events.teams',
            'admin.events.entries.new',
            'admin.events.categories',
            'admin.events.draws',
            'admin.events.individual.hq',
            'admin.events.settings',
            'admin.events.standings',
            'admin.events.announcements',
            'admin.events.withdrawal-review',
            'admin.events.finances',
            'admin.events.transactions',
            'admin.events.payout-requests',
            'admin.events.expenses.edit',
            'backend.event-communications.index',
            'backend.event-mail-log.index',
            'backend.event-mail-log.show',
            'result.show',
            'result.details',
            'backend.events.edit',
            'event.draw.index',
            'draw.index',
            'draw.show',
            'draw.setup.show',
            'draw.edit',
            'draws.show',
            'draws.manage',
            'draws.settings',
            'backend.draw.roundrobin.show',
            'flexible-monrad.show',
            'backend.team-schedule.all',
            'backend.team-schedule.page',
            'backend.event-venue-schedule.index',
            'backend.individual-schedule.page',
            'headOffice.show',
            'backend.team-fixtures.admin',
            'backend.team-fixtures.index',
            'backend.player-performance.ratings',
            'backend.player-performance.index',
            'backend.player-performance.directory',
            'backend.player-performance.show',
            'backend.player-performance.event-ratings',
            'backend.player-performance.masters-review',
            'backend.player.profile',
            'player.index',
            'player.show',
            'player.edit',
            'superadmin.player-plus.index',
            'superadmin.player-plus.show',
            'superadmin.player-plus.manage.index',
            'superadmin.player-plus.manage.show',
        ], true);
    }
}
