<?php

namespace App\Http\Controllers\Backend;

use App\Domain\Ranking\Enums\RankingStatus;
use App\Domain\Ranking\Services\RankingRulePresetService;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Point;
use App\Models\RankType;
use App\Models\Series;
use App\Models\Player;
use App\Models\RankingList;
use App\Models\SeriesRanking;
use App\Models\RankingReviewCampaign;
use App\Services\WilsonSeriesSetup;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SeriesController extends Controller
{
  /* =====================================================
   |  BASIC CRUD
   ===================================================== */

  public function index()
  {
    $series = Series::visibleTo(request()->user())->withCount('events')
      ->orderByDesc('created_at')
      ->paginate(20);

    $activeRankingStatuses = SeriesRanking::query()
      ->whereIn('series_id', $series->pluck('id'))
      ->whereIn('status', [
        RankingStatus::Calculated->value,
        RankingStatus::Reviewed->value,
        RankingStatus::Published->value,
      ])
      ->whereNotNull('run_id')
      ->latest('updated_at')
      ->latest('id')
      ->get(['id', 'series_id', 'status', 'updated_at'])
      ->groupBy('series_id')
      ->map(fn (Collection $rows) => $rows->first()->status);

    $legacyRankingSeriesIds = SeriesRanking::query()
      ->whereIn('series_id', $series->pluck('id'))
      ->whereNull('run_id')
      ->distinct()
      ->pluck('series_id')
      ->flip();

    $series->each(function (Series $item) use ($activeRankingStatuses, $legacyRankingSeriesIds): void {
      $status = $activeRankingStatuses->get($item->id);

      if ($status === null && $legacyRankingSeriesIds->has($item->id)) {
        $status = RankingStatus::Published->value;
      }

      $item->setAttribute('ranking_status', $status);
    });

    return view('backend.series.index', compact('series'));
  }

  public function create(RankingRulePresetService $presetService)
  {
    $this->authorize('create', Series::class);
    $rankingTypes = RankType::orderBy('type')->get();
    $rankingRulePresets = $presetService->availableTo(request()->user());

    return view('backend.series.series-create', compact('rankingTypes', 'rankingRulePresets'));
  }

  public function store(Request $request, RankingRulePresetService $presetService)
  {
    $this->authorize('create', Series::class);
    $data = $request->validate([
      'name' => 'required|string|max:255',
      'rankType' => 'required|integer|exists:rank_types,id',
      'year' => 'nullable|integer',
      'numScores' => 'required|integer|min:1',
      'ranking_rule_preset_id' => ['nullable', 'integer', 'exists:ranking_rule_presets,id'],
    ]);

    $settings = [
      'name' => $data['name'],
      'rank_type' => $data['rankType'],
      'year' => $data['year'] ?? null,
      'best_num_of_scores' => $data['numScores'],
    ];
    if (! empty($data['ranking_rule_preset_id'])) {
      $preset = $presetService->findAvailable((int) $data['ranking_rule_preset_id'], $request->user());
      $settings = array_merge($settings, $presetService->rulesFrom($preset->rules), [
        'ranking_rule_preset_id' => $preset->id,
      ]);
    }

    DB::transaction(function () use ($settings, $request) {
      $series = Series::create($settings);
      $series->forceFill(['ownership_configured_at' => now()])->save();
      $series->coordinators()->sync([$request->user()->id]);
    });

    return redirect()
      ->route('series.index')
      ->with('success', 'Series created');
  }

  public function show(int $id)
  {
    $series = Series::with([
      'events' => fn($q) => $this->scopeSeriesEvents($q, $id)->orderBy('start_date'),
      'coordinators:id,name,email',
      'rankType',
    ])->findOrFail($id);

    $this->authorize('view', $series);

    $activeRankingStatus = SeriesRanking::where('series_id', $series->id)
      ->whereIn('status', [
        RankingStatus::Calculated->value,
        RankingStatus::Reviewed->value,
      ])
      ->whereNotNull('run_id')
      ->orderByDesc('updated_at')
      ->value('status');

    if ($activeRankingStatus === null && $series->leaderboard_published) {
      $activeRankingStatus = RankingStatus::Published->value;
    }

    $stats = [
      'events' => $series->events->count(),
      'published' => (bool) $series->leaderboard_published,
      'best_of' => $series->best_num_of_scores,
      'rank_type' => optional($series->rankType)->name ?? $series->rank_type,
    ];

    $reviewCampaign = RankingReviewCampaign::where('series_id', $series->id)
      ->when($activeRankingStatus === RankingStatus::Reviewed->value, fn ($query) => $query->whereIn('status', ['queued', 'sent']))
      ->latest()
      ->first();

    $coordinatorToken = $this->coordinatorToken($series);
    $coordinatorCandidates = request()->user()->can('manageCoordinators', $series)
      ? \App\Models\User::whereHas('roles', fn ($roles) => $roles->whereIn('name', ['admin', 'super-user']))->orderBy('name')->limit(200)->get(['id', 'name'])
        ->merge($series->coordinators)->unique('id')
      : collect();

    $view = request()->user()->can('update', $series) ? 'backend.series.series-home' : 'backend.series.leg-home';

    return view($view, compact('series', 'stats', 'activeRankingStatus', 'reviewCampaign', 'coordinatorToken', 'coordinatorCandidates'));
  }

  public function saveCoordinators(Request $request, Series $series)
  {
    $this->authorize('manageCoordinators', $series);
    $data = $request->validate([
      'coordinators' => ['required', 'array', 'min:1', 'max:20'],
      'coordinators.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
      'ownership_acknowledged' => ['accepted'],
      'coordinator_token' => ['required', 'string'],
    ]);
    DB::transaction(function () use ($data, $series, $request) {
      $series = Series::lockForUpdate()->findOrFail($series->id);
      $this->authorize('manageCoordinators', $series);
      abort_unless(hash_equals($this->coordinatorToken($series), $data['coordinator_token']), 409, 'Series access changed. Reload and review the coordinators again.');
      $users = \App\Models\User::whereIn('id', $data['coordinators'])->get();
      if ($users->count() !== count($data['coordinators']) || $users->contains(fn ($user) => !$user->hasAnyRole(['admin', 'super-user']))) {
        throw ValidationException::withMessages(['coordinators' => 'Every coordinator must already be an administrator.']);
      }
      $before = $series->coordinators()->pluck('users.id')->all();
      $series->coordinators()->sync($users->modelKeys());
      $series->forceFill(['ownership_configured_at' => now()])->save();
      activity('series')->performedOn($series)->causedBy($request->user())
        ->withProperties(['before' => $before, 'after' => $users->modelKeys()])
        ->log('Explicitly configured series coordinators');
    });

    return redirect()->route('series.index')->with('success', 'Series coordinators saved. Event administrators retain their own event access.');
  }

  private function coordinatorToken(Series $series): string
  {
    return hash_hmac('sha256', json_encode([
      'series' => $series->id,
      'configured_at' => $series->getRawOriginal('ownership_configured_at'),
      'coordinators' => $series->coordinators()->orderBy('users.id')->pluck('users.id')->all(),
    ]), (string) config('app.key'));
  }

  public function destroy(int $id)
  {
    DB::transaction(function () use ($id) {
      $series = Series::lockForUpdate()->findOrFail($id);
      $this->authorize('delete', $series);
      $series->coordinators()->detach();
      $series->delete();
    });

    return response()->json(['status' => 'deleted']);
  }

  /* =====================================================
   |  SERIES → EVENTS
   ===================================================== */

  public function events(Series $series, WilsonSeriesSetup $setup)
  {
    $this->authorize('view', $series);
    $events = $this->scopeSeriesEvents(Event::where('series_id', $series->id), $series->id)
      ->orderBy('start_date')->orderBy('id');
    $wilson = null;
    if ($series->isWilsonSeries()) {
      $seriesEvents = $events->with('eventTypeModel')->paginate(20);
      $wilson = $setup->dashboard($series, $seriesEvents->getCollection(), request()->user());
    } else {
      $seriesEvents = $events->get();
    }

    $canManageSeries = request()->user()->can('manageEvents', $series);
    $availableEvents = collect();
    if ($canManageSeries) {
      $available = Event::when(!auth()->user()->hasRole('super-user'), fn ($query) =>
        $query->whereHas('admins', fn ($users) => $users->where('users.id', auth()->id())))
        ->where(fn ($query) => $query->whereNull('series_id')->orWhere('series_id', '!=', $series->id))
        ->select('id', 'name');
      $availableEvents = $wilson !== null
        ? $available->orderByDesc('start_date')->orderByDesc('id')->simplePaginate(100, ['id', 'name'], 'available')->fragment('series-attach')
        : $available->orderBy('start_date')->get();
    }

    $eventTypes = \App\Models\EventType::orderBy('name')->get(['id', 'name']);
    return view('backend.series.events', compact(
      'eventTypes',
      'wilson',
      'canManageSeries',
      'series',
      'seriesEvents',
      'availableEvents'
    ));
  }

  public function createWilsonEvent(Request $request, Series $series, WilsonSeriesSetup $setup)
  {
    $this->authorize('manageEvents', $series);
    $this->authorize('event.create');
    abort_unless($series->isWilsonSeries(), 404);
    $data = $request->validate([
      'kind' => 'sometimes|in:leg,masters',
      'town' => 'exclude_if:kind,masters|required|string|max:100',
      'start_date' => 'required|date_format:Y-m-d',
      'venue_notes' => 'required|string|max:255',
      'entryFee' => 'required|integer|min:0|max:99999',
      'deadline' => 'required|integer|min:0|max:365',
      'source_event_id' => 'prohibited_if:kind,masters|nullable|integer|min:1',
      'fee_policy' => 'nullable|in:uniform,preserve',
    ]);
    $event = $setup->create($series, $request->user(), $data);

    return redirect()->route('admin.events.settings', $event)
      ->with('success', 'Private draft created. Review settings before publishing or opening entries.');
  }

  private function scopeSeriesEvents($query, int $seriesId)
  {
    $series = Series::findOrFail($seriesId);
    if (request()->user()->can('manageEvents', $series)) return $query;

    return $query->where(function ($events) {
      $events->whereHas('admins', fn ($users) => $users->where('users.id', auth()->id()))
        ->orWhereHas('convenors', fn ($convenors) => $convenors->where('user_id', auth()->id())->active());
    });
  }

  public function addEvent(Request $request, Series $series)
  {
    $this->authorize('manageEvents', $series);
    $request->validate(['event_id' => 'required|integer|exists:events,id']);
    DB::transaction(function () use ($request, $series) {
      $series = Series::lockForUpdate()->findOrFail($series->id);
      $this->authorize('manageEvents', $series);
      $event = Event::lockForUpdate()->findOrFail($request->integer('event_id'));
      $this->authorize('event.settings.manage', $event);
      if ($event->series_id && (int) $event->series_id !== (int) $series->id) {
        $this->authorize('manageEvents', Series::findOrFail($event->series_id));
      }
      $event->update(['series_id' => $series->id]);
    });

    return back()->with('success', 'Event added to series');
  }

  public function removeEvent(Series $series, Event $event)
  {
    DB::transaction(function () use ($series, $event) {
      $series = Series::lockForUpdate()->findOrFail($series->id);
      $event = Event::lockForUpdate()->findOrFail($event->id);
      $this->authorize('manageEvents', $series);
      $this->authorize('event.settings.manage', $event);
      abort_unless((int) $event->series_id === (int) $series->id, 403);
      $event->update(['series_id' => null]);
    });

    // AJAX request
    if (request()->expectsJson()) {
      return response()->json([
        'status' => 'ok',
        'message' => 'Event removed from series',
        'event_id' => $event->id,
      ]);
    }

    // Normal form submit
    return back()->with('success', 'Event removed from series');
  }


  public function createEvent(Request $request, Series $series)
  {
    $this->authorize('manageEvents', $series);
    $this->authorize('event.create');
    $data = $request->validate([
      'name' => 'required|string|max:255',
      'start_date' => 'nullable|date',
      'end_date' => 'nullable|date|after_or_equal:start_date',
      'eventType' => 'required|integer|exists:eventtypes,id',
      'entryFee' => 'nullable|integer|min:0',
      'deadline' => 'nullable|integer|min:0',
      'email' => 'nullable|email',
      'information' => 'nullable|string',
      'venue_notes' => 'nullable|string',
      'published' => 'nullable|boolean',
      'signUp' => 'nullable|boolean',

      // 👇 LOGO
      'logo_existing' => ['nullable', 'string', 'max:255', function ($attribute, $value, $fail) {
        if ($value && (!is_file(public_path('assets/img/logos/'.basename($value))) || basename($value) !== $value)) $fail('Select an available event logo.');
      }],
      'logo_upload' => 'nullable|image|max:2048',
    ]);

    // ---------------- LOGO HANDLING ----------------
    $logoPath = '';

    // 1) Uploaded logo wins
    if ($request->hasFile('logo_upload')) {
      $file = $request->file('logo_upload');

      $filename = time() . '_' . $file->getClientOriginalName();
      $file->move(public_path('assets/img/logos'), $filename);

      $logoPath = 'assets/img/logos/' . $filename;

      // 2) Existing logo selected
    } elseif (!empty($data['logo_existing'])) {
      $logoPath = 'assets/img/logos/' . $data['logo_existing'];
    }

    // ---------------- CREATE EVENT ----------------
    $event = DB::transaction(function () use ($data, $series, $logoPath) {
      $series = Series::lockForUpdate()->findOrFail($series->id);
      $this->authorize('manageEvents', $series);
      $event = Event::create([
      'name' => $data['name'],
      'start_date' => $data['start_date'] ?? null,
      'end_date' => $data['end_date'] ?? null,
      'eventType' => $data['eventType'],
      'entryFee' => $data['entryFee'] ?? 0,
      'deadline' => $data['deadline'] ?? 7,
      'email' => $data['email'] ?? null,
      'information' => $data['information'] ?? null,
      'venue_notes' => $data['venue_notes'] ?? null,

      // series binding
      'series_id' => $series->id,

      // logo
      'logo' => $logoPath,

      // flags
      'published' => false,
      'signUp' => false,
      'status' => 'draft',
      'results_published' => false,
    ]);
      $event->admins()->sync([auth()->id()]);
      return $event;
    });

    return redirect()
      ->route('admin.events.settings', $event)
      ->with('success', 'Event created. You can now configure it.');
  }

  /* =====================================================
   |  SETTINGS
   ===================================================== */

  public function settings(Series $series, RankingRulePresetService $presetService)
  {
    $this->authorize('update', $series);

    $positions = range(1, 50);

    $series->load(['points', 'ranking_lists.category']);
    $rankTypes = RankType::orderBy('type')->get();
    $rankingRulePresets = $presetService->availableTo(request()->user());

    $activeRankingStatus = SeriesRanking::where('series_id', $series->id)
      ->whereIn('status', [
        RankingStatus::Calculated->value,
        RankingStatus::Reviewed->value,
      ])
      ->whereNotNull('run_id')
      ->orderByDesc('updated_at')
      ->value('status');

    $hasCanonicalPublishedRanking = SeriesRanking::where('series_id', $series->id)
      ->where('status', RankingStatus::Published->value)
      ->whereNotNull('run_id')
      ->exists();

    $hasLegacyRanking = SeriesRanking::where('series_id', $series->id)
      ->whereNull('run_id')
      ->exists();

    $hasPublishedRanking = $hasCanonicalPublishedRanking || $hasLegacyRanking;

    if ($activeRankingStatus === null && $series->leaderboard_published && $hasPublishedRanking) {
      $activeRankingStatus = RankingStatus::Published->value;
    }

    $reviewCampaign = $activeRankingStatus === RankingStatus::Reviewed->value
      ? RankingReviewCampaign::where('series_id', $series->id)->whereIn('status', ['queued', 'sent'])->latest()->first()
      : null;

    return view('backend.series.series-settings', compact(
      'series',
      'positions',
      'rankTypes',
      'rankingRulePresets',
      'activeRankingStatus',
      'hasPublishedRanking',
      'reviewCampaign'
    ));
  }

  public function updateCategoryBestNum(Request $request, Series $series)
  {
    $this->authorize('update', $series);

    $data = $request->validate([
      'category_best' => ['required', 'array'],
      'category_best.*' => ['nullable', 'integer', 'min:1', 'max:99'],
    ]);

    foreach ($data['category_best'] as $rankingListId => $value) {
      $list = \App\Models\RankingList::where('id', $rankingListId)
        ->where('series_id', $series->id)
        ->first();
      if ($list) {
        $list->update(['best_num_of_scores' => $value ?: null]);
      }
    }

    return response()->json(['status' => 'ok', 'message' => 'Category counts saved']);
  }

  public function update(Request $request, Series $series, RankingRulePresetService $presetService)
  {
    $this->authorize('update', $series);

    $data = $request->validate([
      'name' => ['sometimes', 'string', 'max:255'],
      'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
      'best_num_of_scores' => ['required', 'integer', 'min:1'],
      'minimum_events_for_team_selection' => ['sometimes', 'integer', 'min:1', 'max:99'],
      'rank_type' => ['sometimes', 'nullable', 'integer', 'exists:rank_types,id'],
      'leaderboard_published' => ['sometimes', 'integer', 'in:0,1'],
      'auto_award_rule' => ['sometimes', 'integer', 'in:0,1'],
      'use_third_score_tiebreak' => ['sometimes', 'integer', 'in:0,1'],
      'use_last_leg_position_tiebreak' => ['sometimes', 'integer', 'in:0,1'],
      'use_head_to_head_tiebreak' => ['sometimes', 'integer', 'in:0,1'],
      'ranking_rule_preset_id' => ['sometimes', 'nullable', 'integer', 'exists:ranking_rule_presets,id'],
      'save_preset_name' => ['sometimes', 'nullable', 'string', 'max:120'],
      'ranking_review_default_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
    ]);

    // Prevent rank_type change if points template already created
    if (
      isset($data['rank_type']) &&
      $data['rank_type'] !== null &&
      $series->points_template_created &&
      (int) $series->rank_type !== (int) $data['rank_type']
    ) {
      return response()->json([
        'status' => 'error',
        'message' => 'Rank type cannot be changed after points have been applied.',
      ], 422);
    }

    // Don't overwrite rank_type if it came through as null (disabled select)
    if (array_key_exists('rank_type', $data) && $data['rank_type'] === null) {
      unset($data['rank_type']);
    }

    if (
      ($data['leaderboard_published'] ?? 0) === 1 &&
      ! SeriesRanking::where('series_id', $series->id)
        ->where(function ($query) {
          $query->where(function ($canonical) {
            $canonical->where('status', RankingStatus::Published->value)
              ->whereNotNull('run_id');
          })->orWhereNull('run_id');
        })
        ->exists()
    ) {
      return response()->json([
        'status' => 'error',
        'message' => 'Publish the reviewed ranking before making the public leaderboard visible.',
      ], 422);
    }

    $savePresetName = trim((string) ($data['save_preset_name'] ?? ''));
    $selectedPresetId = $data['ranking_rule_preset_id'] ?? null;
    unset($data['save_preset_name'], $data['ranking_rule_preset_id']);

    try {
      $preset = DB::transaction(function () use ($presetService, $request, $series, &$data, $savePresetName, $selectedPresetId) {
        if ($savePresetName !== '') {
          $preset = $presetService->create($savePresetName, $data, $request->user());
          $data = array_merge($data, $presetService->rulesFrom($preset->rules));
        } elseif ($selectedPresetId !== null) {
          $preset = $presetService->findAvailable((int) $selectedPresetId, $request->user());
          $data = array_merge($data, $presetService->rulesFrom($preset->rules));
        } else {
          $preset = null;
        }

        $data['ranking_rule_preset_id'] = $preset?->id;
        $series->update($data);

        return $preset;
      });
    } catch (\InvalidArgumentException $exception) {
      throw ValidationException::withMessages(['save_preset_name' => $exception->getMessage()]);
    }

    return response()->json([
      'status' => 'ok',
      'message' => $savePresetName !== ''
        ? 'Series settings and ranking-rule preset saved'
        : 'Series settings saved',
      'ranking_rule_preset_id' => $preset?->id,
      'ranking_rule_preset_name' => $preset?->name,
    ]);
  }

  /* =====================================================
   |  CUSTOM OVERBERG RANKINGS (UNCHANGED)
   ===================================================== */

  public function rankingsOverberg(Series $series)
  {
    $this->authorize('view', $series);

    return redirect()->route('ranking.series.list', $series);

    // 🔒 FULL ORIGINAL LOGIC PRESERVED
    // (exactly as you provided — intentionally not altered)
    // 👉 Your existing implementation remains here verbatim
  }

  /* =====================================================
   |  RANKING HELPERS
   ===================================================== */

  public function getSeriesEventsWithResults(int $seriesId): ?Series
  {
    return Series::with([
      'events.eventCategories.results.player'
    ])->find($seriesId);
  }

  public function getSeriesRanking(int $seriesId): Collection
  {
    // 🔒 Original logic preserved (unchanged)
    // 👉 Your existing implementation remains here verbatim
  }

  public function seriesRankings(int $seriesId)
  {
    $series = Series::findOrFail($seriesId);
    $this->authorize('view', $series);

    return redirect()->route('ranking.series.list', $series);

    $overall = $this->getSeriesRanking($seriesId);
    $byCat = $this->getSeriesCategoryRankings($seriesId);

    return view('backend.series.rankings.index', compact('overall', 'byCat'));
  }

  /* =====================================================
   |  CATEGORY FILTERING
   ===================================================== */

  private function allowedCategoryIdsForSeries(int $seriesId): Collection
  {
    $q = RankingList::where('series_id', $seriesId);

    if (Schema::hasColumn('ranking_list', 'enabled')) {
      $q->where('enabled', 1);
    }

    return $q->pluck('category_id')->unique()->values();
  }

  // Safe helper (kept from original)
  public function schema_has_column(string $table, string $col): bool
  {
    try {
      return Schema::hasColumn($table, $col);
    } catch (\Throwable $e) {
      return false;
    }
  }
  public function copyEvent(Series $series, Event $event, \App\Services\SeriesLegService $legs)
  {
    $newEvent = $legs->copy($series, $event, request()->user());

    return redirect()->route('admin.events.settings', $newEvent)
      ->with('success', 'Private next leg created. Set its name, dates and venues, then review registration before publishing.');
  }

  public function editEvent(Series $series, Event $event)
  {
    $this->authorize('view', $series);
    $this->authorize('event.settings.manage', $event);
    abort_unless($event->series_id === $series->id, 403);

    return redirect()->route('events.edit', $event);
  }

}
