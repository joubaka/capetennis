<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\CalendarRegion;
use App\Models\Event;
use App\Models\EventPositionRanking;
use App\Models\EventType;
use App\Models\Player;
use App\Models\PlayerRegistration;
use App\Models\Position;
use App\Models\RankingScores;
use App\Models\Registration;
use App\Models\RegistrationOrderItems;
use App\Models\Series;
use App\Models\TeamPlayer;
use App\Models\User;
use App\Models\UserPlayer;
use App\Services\Ranking\EventPositionRankingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HomeController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    function get_players()
    {
        //get all duplicate names
        $dup_players = Player::all()->groupBy('full_name')->filter(function ($item) {
            return $item->count() > 1;
        });
        throw new \RuntimeException('This legacy duplicate-player maintenance action is disabled.');
        foreach ($dup_players as $name => $profiles) {

            foreach ($profiles as $key => $profile) {
                if ($profile->registrations->count() > 0) {
                    //dd($profile->id);
                    $p['name'][] = $name;
                    $p['registration'][] = $name . ' ' . $profile->registrations->count();
                } else {




                    if ($profile->team->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'team';
                        $tp = TeamPlayer::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);

                    } else if ($profile->rankings->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'rank';
                        $tp = RankingScores::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else if ($profile->allPositions->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'rank';
                        $tp = Position::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else if ($profile->registrations_order_items->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'order';
                        $tp = RegistrationOrderItems::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else {
                        if($profile->registrations->count() == 0){
                              Player::where('id', $profile->id)->delete();
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'was deleted';
                        }else{
                            $p['name'][] = $name;
                            $p['registration'][] = $name . ' ' . 'reg found';
                        }

                    }
                }
            }
        }
        $players = Player::all();
        foreach ($players as $key => $value) {

            $value->users()->attach($value->userId);
        }



        if(isset($p)){

            throw new \RuntimeException('This legacy duplicate-player maintenance action is disabled.');
        }else{
               throw new \RuntimeException('This legacy duplicate-player maintenance action is disabled.'); /*
               $dup_players = Player::all()->groupBy('full_name')->filter(function ($item) {
            return $item->count() > 1;
        }); */






    }
        }
    public function mergePlayers(){

        $dup_players = Player::with('registrations')->get()->groupBy('full_name')->filter(function ($item) {
            return $item->count() > 1;
        });

        foreach ($dup_players as $name => $profiles) {

            foreach ($profiles as $key => $profile) {
                if ($profile->registrations->count() > 0) {

                    foreach($profile->registrations as $reg){






                    }
                    $p['name'][] = $name;
                    $p['registration'][] = $name . ' ' . $profile->registrations->count();

                } else {




                    if ($profile->team->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'team';
                        $tp = TeamPlayer::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);

                    } else if ($profile->rankings->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'rank';
                        $tp = RankingScores::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else if ($profile->allPositions->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'rank';
                        $tp = Position::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else if ($profile->registrations_order_items->count() > 0) {
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'order';
                        $tp = RegistrationOrderItems::where('player_id',$profile->id)->update(['player_id' => $profiles[0]->id]);
                    } else {

                        if($profile->registrations->count() == 0){
                              Player::where('id', $profile->id)->delete();
                        $p['name'][] = $name;
                        $p['registration'][] = $name . ' ' . 'was deleted';
                        }else{
                            $p['name'][] = $name;
                            $p['registration'][] = $name . ' ' . 'reg found';
                        }

                    }
                }
            }
        }

        $dup_players = Player::with('registrations')->get()->groupBy('full_name')->filter(function ($item) {
            return $item->count() > 1;
        });
        throw new \RuntimeException('This legacy duplicate-player maintenance action is disabled.');

    }

    public function index()
    {
        $series = Series::query()
            ->where('leaderboard_published', true)
            ->orderByDesc('year')
            ->orderBy('name')
            ->get(['id', 'name']);

        $positionRankings = EventPositionRanking::query()
            ->where('published', true)
            ->orderByDesc('year')
            ->orderBy('title')
            ->limit(50)
            ->get()
            ->filter(fn ($ranking) => app(EventPositionRankingService::class)->visible($ranking));

        $rankingLinks = $positionRankings->map(fn ($ranking) => [
            'name' => $ranking->title,
            'url' => route('event-position-rankings.show', $ranking),
        ])->concat($series->map(fn ($value) => [
            'name' => $value->name,
            'url' => route('frontend.ranking.show', $value->id),
        ]));

        return view('frontend.home', [
            'rankingLinks' => $rankingLinks,
            'calendarRegions' => CalendarRegion::activeOptions(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }



  public function get_events(Request $request)
  {
    $startedAt = hrtime(true);
    $requestId = (string) Str::uuid();
    $period = in_array($request->get('period'), ['upcoming', 'past', 'all'], true)
      ? $request->get('period')
      : 'upcoming';
    $search = mb_substr(trim((string) $request->get('search', '')), 0, 100);
    $calendarRegions = CalendarRegion::activeOptions();
    $region = $request->query('region');
    if (!is_string($region) || !array_key_exists($region, $calendarRegions)) {
      $region = null;
    }

    $eventLog = Log::channel('home-events');
    $eventLog->info('Home event feed request started.', [
      'request_id' => $requestId,
      'user_id' => $request->user()?->id,
      'authenticated' => $request->user() !== null,
      'period' => $period,
      'page' => max(1, (int) $request->get('page', 1)),
      'search_length' => mb_strlen($search),
    ]);

    try {

    $query = Event::query()
      ->visibleTo($request->user())
      ->select([
        'id',
        'name',
        'start_date',
        'end_date',
        'deadline',
        'logo',
        'eventType',
        'calendar_region',
        'published',
        'signUp',
      ])->with('eventTypeModel');

    if (\Illuminate\Support\Facades\Schema::hasTable('camp_configurations')) {
      $query->with('campConfiguration:event_id,registration_closes_at');
    }
    $certification = app(\App\Services\Draw\CtrCertificationStatus::class);
    $certification->preparePublicQuery($query);

    if ($region !== null) {
      $query->where('calendar_region', $region);
    }

    // 🔍 SEARCH FILTER
    if (!empty($search)) {
      $query->where('name', 'like', '%' . $search . '%');
    }

    // 📅 PERIOD FILTER
    if ($period === 'past') {
      $query
        ->where(function ($query) {
          $query->whereDate('end_date', '<', Carbon::today())
            ->orWhere(function ($query) {
              $query->whereNull('end_date')
                ->whereDate('start_date', '<', Carbon::today());
            });
        })
        ->orderBy('start_date', 'desc');

    } elseif ($period === 'upcoming') {
      $query
        ->where(function ($query) {
          $query->whereDate('end_date', '>=', Carbon::today())
            ->orWhere(function ($query) {
              $query->whereNull('end_date')
                ->whereDate('start_date', '>=', Carbon::today());
            });
        })
        ->orderBy('start_date', 'asc');

    } else {
      $query->orderBy('start_date', 'desc');
    }

    $events = $query->orderBy('id')->paginate(20);
    $now = now();
    $data = $events->getCollection()->map(function (Event $event) use ($calendarRegions, $certification, $now) {
      $lastDay = $event->end_date ?? $event->start_date;
      $showWindow = $event->published && $lastDay && $lastDay->gte($now->copy()->startOfDay());
      $close = $showWindow ? $event->registrationClosesAt() : null;
      $window = null;
      if ($showWindow) {
        $window = $event->registrationIsOpen($now) ? 'open' : 'closed';
        if ($window === 'open' && $close && $close->lte($now->copy()->addDays(3))) {
          $window = 'closing_soon';
        }
      }
      $payload = [
        'id' => $event->id,
        'name' => $event->name,
        'start_date' => $event->start_date?->toDateString(),
        'end_date' => $event->end_date?->toDateString(),
        'deadline' => $event->deadline,
        'logo' => $event->logo,
        'calendar_region' => $event->calendar_region,
        'calendar_region_label' => $calendarRegions[$event->calendar_region ?? ''] ?? null,
        'ctr_approved' => $certification->approvedForPublic($event),
        'registration_window' => $window,
        'registration_closes_at' => $close && $close->gte($now) ? $close->toIso8601String() : null,
      ];

      return $payload;
    })->values();

    $response = response()->json([
      'data' => $data,
      'meta' => [
        'current_page' => $events->currentPage(),
        'last_page' => $events->lastPage(),
        'per_page' => $events->perPage(),
        'total' => $events->total(),
      ],
    ]);

    $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
    $eventLog->info('Home event feed request completed.', [
      'request_id' => $requestId,
      'user_id' => $request->user()?->id,
      'period' => $period,
      'page' => $events->currentPage(),
      'last_page' => $events->lastPage(),
      'returned_count' => $data->count(),
      'total_count' => $events->total(),
      'duration_ms' => $durationMs,
    ]);

    return $response->header('X-Home-Events-Request-Id', $requestId);
    } catch (\Throwable $exception) {
      $eventLog->error('Home event feed request failed.', [
        'request_id' => $requestId,
        'user_id' => $request->user()?->id,
        'period' => $period,
        'page' => max(1, (int) $request->get('page', 1)),
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
      ]);

      throw $exception;
    }
  }

}
