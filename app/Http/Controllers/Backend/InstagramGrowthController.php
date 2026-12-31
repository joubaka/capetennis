<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Services\InstagramGrowthSync;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class InstagramGrowthController extends Controller
{
    public const PLACEMENTS = [
        'home' => 'Homepage',
        'registration' => 'Registration confirmation',
        'popup' => 'Registration popup',
        'results' => 'Tournament results',
        'rankings' => 'CTR rankings',
        'dashboard' => 'Player dashboard',
        'draws' => 'Draws',
        'schedules' => 'Schedules',
        'email' => 'Confirmation email',
        'footer' => 'Website footer',
        'poster' => 'Poster QR',
        'pdf' => 'Tournament PDF',
        'achievement' => 'Player achievement',
    ];

    public function follow(Request $request, string $placement): RedirectResponse
    {
        // Link previews, email scanners and browser prefetches are not intentional visits.
        if ($request->isMethod('GET') && ! $request->prefetch()
            && ! preg_match('/bot|crawler|spider|preview|facebookexternalhit|whatsapp|safelinks/i', $request->userAgent() ?? '')) {
            rescue(function () use ($request, $placement) {
                RateLimiter::attempt('ig-follow:'.sha1($request->ip()), 30, function () use ($placement) {
                    $key = [
                        'click_date' => CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE)->toDateString(),
                        'placement' => $placement,
                    ];
                    DB::table('instagram_placement_clicks')->insertOrIgnore($key);
                    DB::table('instagram_placement_clicks')->where($key)->increment('clicks');
                });
            });
        }

        return redirect()->away('https://www.instagram.com/capetennis1/', 302, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function click()
    {
        $day = ['click_date' => CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE)->toDateString()];
        DB::table('instagram_growth_clicks')->insertOrIgnore($day);
        DB::table('instagram_growth_clicks')->where($day)->increment('clicks');

        return response()->noContent();
    }

    public function sync(InstagramGrowthSync $sync)
    {
        return $sync->run()
            ? to_route('superadmin.marketing.growth.index')->with('success', 'Follower count refreshed.')
            : to_route('superadmin.marketing.growth.index')->withErrors('Refresh failed. Check the Instagram connection and account permissions. Saved history is unchanged.');
    }

    public function index()
    {
        $today = CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE);
        $username = strtolower(config('instagram.username') ?: 'capetennis1');
        $snapshots = DB::table('instagram_growth_snapshots')->where('username', $username)
            ->where('snapshot_date', '<=', $today->toDateString())
            ->orderByDesc('snapshot_date')->limit(31)->get()->keyBy('snapshot_date');
        $latest = $snapshots->first();
        $change = null;
        if ($latest) {
            $previous = $snapshots->get(CarbonImmutable::parse($latest->snapshot_date)->subDays(7)->toDateString());
            if ($previous) {
                $change = $latest->followers - $previous->followers;
            }
        }
        $trend = $snapshots->filter(fn ($row) => $row->snapshot_date >= $today->subDays(29)->toDateString())->reverse();
        $window = [$today->subDays(6)->toDateString(), $today->toDateString()];
        $counts = DB::table('instagram_placement_clicks')->whereBetween('click_date', $window)
            ->selectRaw('placement, SUM(clicks) as total')->groupBy('placement')->pluck('total', 'placement');
        // Older homepage versions reported clicks via a separate beacon.
        $counts['home'] = $counts->get('home', 0)
            + DB::table('instagram_growth_clicks')->whereBetween('click_date', $window)->sum('clicks');
        $placements = collect(self::PLACEMENTS)->mapWithKeys(fn ($label, $key) => [
            $label => (int) $counts->get($key, 0),
        ])->sortDesc();
        $clicks = $placements->sum();
        $media = $snapshots->first(fn ($row) => $row->posts !== null);
        $posts = collect(json_decode($media->posts ?? '[]', true))
            ->sortByDesc(fn ($post) => $post['reach'] ?? -1);
        $calendar = collect(range(0, 6))->map(function ($offset) use ($today) {
            $day = $today->addDays($offset);
            [$idea, $kind] = match ($day->dayOfWeekIso) {
                1 => ['Weekly results wrap', 'weekly-auto'],
                2 => ['Explain one CTR question', null],
                3 => ['Celebrate a player milestone with permission', 'monthly'],
                4 => ['Poll coaches on a training tip', null],
                5 => ['Entries closing soon', 'friday'],
                6 => ['Film a short court tour', null],
                7 => ['Ask a local club to share the recap', 'weekly-auto'],
            };

            return [$day, $idea, $kind];
        });

        return view('backend.marketing.growth', compact('today', 'username', 'latest', 'change', 'trend', 'clicks', 'placements', 'media', 'posts', 'calendar'));
    }
}
