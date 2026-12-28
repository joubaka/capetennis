<?php

namespace Tests\Feature\Draw;

use App\Models\Draw;
use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\DrawSetting;
use App\Models\Event;
use App\Models\FlexibleMonradDraw;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class HeadOfficeDrawOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The controller normally supplies this required stale-publication token.
        view()->share('schedulePublicationRevision', 'synthetic-publication-revision');
    }

    public function test_team_overview_compiles_to_valid_php(): void
    {
        $compiled = app('blade.compiler')->compileString(
            file_get_contents(resource_path('views/backend/headOffice/team-event-show.blade.php'))
        );

        // Parse the full template, including code in branches with no draws.
        token_get_all($compiled, TOKEN_PARSE);
        $this->assertStringContainsString('$hasOrderOfPlay =', $compiled);
    }

    public function test_public_event_with_ctr_badge_compiles_to_valid_php(): void
    {
        $compiled = app('blade.compiler')->compileString(
            file_get_contents(resource_path('views/frontend/event/show.blade.php'))
        );
        token_get_all($compiled, TOKEN_PARSE);
        $this->assertStringContainsString('event-ctr-certified', $compiled);
        $this->assertStringContainsString('approvedForPublic($event)', $compiled);
        $this->assertStringContainsString('CTR Approved', $compiled);
    }

    public function test_event_categories_with_pathway_fields_compiles_to_valid_php(): void
    {
        $compiled = app('blade.compiler')->compileString(
            file_get_contents(resource_path('views/backend/event/categories.blade.php'))
        );
        token_get_all($compiled, TOKEN_PARSE);
        $this->assertStringContainsString('$levelResolver =', $compiled);
    }

    private function draw(bool $flexible = false): Draw
    {
        $draw = (new Draw)->forceFill([
            'id' => 42, 'event_id' => 233, 'drawName' => 'U/10 Boys',
            'published' => false, 'locked' => false, 'is_flexible' => $flexible,
            'draw_fixtures_count' => 12,
            'round_robin_fixture_count' => 12,
            'round_robin_completed_count' => 0,
            'playoff_fixture_count' => 0,
        ]);
        $draw->setRelation('settings', (new DrawSetting)->forceFill([
            'workflow' => $flexible ? 'custom_monrad' : 'round_robin_playoffs',
        ]));
        $draw->setRelation('venues', collect());
        $draw->setRelation('event', (new Event)->forceFill(['id' => 233]));
        $draw->setRelation('flexibleMonrad', $flexible
            ? (new FlexibleMonradDraw)->forceFill(['draw_id' => 42, 'revision' => 7, 'graph' => []])
            : null);

        return $draw;
    }

    public function test_scheduled_venues_display_without_configured_venues_and_stay_outside_the_editable_summary(): void
    {
        $draw = $this->draw();
        $draw->scheduled_venue_names = ['Alpha <courts>', 'Beta courts'];
        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();
        $this->assertStringContainsString('Alpha &lt;courts&gt;, Beta courts', $html);
        $this->assertStringNotContainsString('Venues not set', $html);
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//span[contains(@class,"draw-venues")]//span[contains(@class,"draw-scheduled-venues")]')->length);
        $this->assertStringContainsString('Planned:', $html);
    }

    public function test_configured_venues_are_labelled_planned_and_empty_draws_remain_clear(): void
    {
        $draw = $this->draw();
        $venue = (new \App\Models\Venue)->forceFill(['name' => 'Planned courts']);
        $venue->setRelation('pivot', (new \Illuminate\Database\Eloquent\Relations\Pivot)->forceFill(['num_courts' => 3]));
        $draw->setRelation('venues', collect([$venue]));
        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();
        $this->assertStringContainsString('Planned:', $html);
        $this->assertStringContainsString('Planned courts (3 courts)', $html);
        $this->assertStringNotContainsString('draw-scheduled-venues', $html);
        $empty = view('backend.headOffice.partials.individual-draw-row', ['draw' => $this->draw()])->render();
        $this->assertStringContainsString('Venues not set', $empty);
    }

    public function test_flexible_draw_uses_editor_publication_instead_of_rejected_legacy_toggle(): void
    {
        Gate::before(fn (?User $user) => true);
        $html = view('backend.headOffice.partials.individual-draw-row', ['draw' => $this->draw(true)])->render();

        $this->assertStringContainsString(route('backend.draw.roundrobin.show', 42), $html);
        $this->assertStringContainsString(route('backend.draw.roundrobin.show', 42).'#edit-starting-positions', $html);
        $this->assertStringContainsString('>Edit draw</a>', $html);
        $this->assertStringContainsString(route('backend.event-venue-schedule.index', ['event' => 233, 'draw_ids' => [42]]), $html);
        $this->assertStringContainsString(route('backend.draw.roundrobin.show', 42).'#print', $html);
        $this->assertStringContainsString(route('flexible-monrad.publish', 42), $html);
        $this->assertStringContainsString('data-revision="7"', $html);
        $this->assertStringContainsString('dropdown-item toggle-publish', $html);
        $this->assertStringContainsString('>Publish</span>', $html);
        $this->assertStringNotContainsString(route('draw.toggle.publish', 42), $html);
        $this->assertStringNotContainsString('Publication in draw editor', $html);
        $this->assertStringContainsString('Custom Monrad', $html);
        $this->assertStringContainsString('12 matches', $html);
        $this->assertSame(1, substr_count($html, '>Manage draw</a>'));
        $this->assertStringContainsString('Continue setup</a>', $html);
        $this->assertStringNotContainsString('>Open draw ', $html);
        $this->assertStringContainsString('aria-label="Actions for U/10 Boys"', $html);
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $this->assertSame(6, $xpath->query('//ul[contains(@class,"dropdown-menu")]/li/*[self::a or self::button]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class,"draw-advanced-actions") and not(@open)]')->length);
        $this->assertSame(1, $xpath->query('//details//button[contains(@class,"btn-delete-draw")]')->length);
        $this->assertStringContainsString('data-bs-auto-close="outside"', $html);
        foreach (['Setup guide</a>', '>Players</a>', '>Draw settings</a>', '>Schedule by day</a>'] as $redundant) $this->assertStringNotContainsString($redundant, $html);
    }

    public function test_seed_display_action_is_local_to_flexible_draws_and_available_when_locked(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw(true);
        $draw->locked = true;
        $before = $draw->getAttributes();
        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();
        $this->assertStringContainsString('data-draw-seed-display="42"', $html);
        $this->assertStringContainsString('data-draw-name="U/10 Boys">Show/hide seeds', $html);
        $this->assertSame($before, $draw->getAttributes());
        $legacy = view('backend.headOffice.partials.individual-draw-row', ['draw' => $this->draw()])->render();
        $this->assertStringNotContainsString('data-draw-seed-display=', $legacy);
        $modal = view('backend.headOffice.partials.draw-seed-display-modal')->render();
        $this->assertStringContainsString('id="draw-seed-display-dialog"', $modal);
        $this->assertStringContainsString('value="all">All available seeds', $modal);
        $this->assertStringContainsString('value="custom">Choose a limit', $modal);
        $this->assertStringContainsString('public visibility setting stay unchanged', $modal);
        if ($snapshot = getenv('DRAW_SEED_DISPLAY_SNAPSHOT')) file_put_contents($snapshot, $html.$modal.'<p id="draw-seed-display-feedback" role="status"></p>');
    }

    public function test_legacy_draw_retains_settings_and_publication_routes(): void
    {
        Gate::before(fn (?User $user) => true);
        $html = view('backend.headOffice.partials.individual-draw-row', ['draw' => $this->draw()])->render();

        foreach (['backend.draw.roundrobin.show', 'draw.toggle.publish', 'draws.destroy'] as $route) {
            $this->assertStringContainsString(route($route, 42), $html);
        }
        $this->assertSame(1, substr_count($html, 'btn-add-venues'));
        $this->assertStringContainsString('aria-label="Publish U/10 Boys"', $html);
        $this->assertStringContainsString('12 results left', $html);
        $this->assertStringContainsString('data-progress-ready="0"', $html);
        $this->assertMatchesRegularExpression('/class="dropdown-item progress-draw"[^>]*disabled/', $html);
    }

    public function test_progress_action_enables_automatically_when_the_last_round_robin_result_exists(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw();
        $draw->round_robin_completed_count = 12;

        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('Review &amp; progress', $html);
        $this->assertStringContainsString('data-progress-ready="1"', $html);
        $this->assertStringNotContainsString('progress-draw" disabled', $html);
        $this->assertStringContainsString('12/12 RR results', $html);
    }

    public function test_completed_locked_draw_does_not_offer_a_misleading_progress_action(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw();
        $draw->round_robin_completed_count = 12;
        $draw->locked = true;

        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('<span>Locked</span>', $html);
        $this->assertStringContainsString('data-progress-ready="0"', $html);
    }

    public function test_pending_late_withdrawal_displays_an_alarm_badge_on_the_draw(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw(true);
        $draw->flexibleMonrad->graph = [
            'late_withdrawals' => ['501' => ['initiated_by' => 'player']],
            'withdrawn' => [],
        ];

        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('draw-attention-badge', $html);
        $this->assertStringContainsString('1 late withdrawal', $html);
        $this->assertStringContainsString('requires attention in U/10 Boys', $html);

        $draw->flexibleMonrad->graph = [
            'late_withdrawals' => ['501' => ['initiated_by' => 'player']],
            'withdrawn' => [501],
        ];
        $resolved = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();
        $this->assertStringNotContainsString('draw-attention-badge', $resolved);
    }

    public function test_prepared_schedule_has_an_explicit_publication_action(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw();
        $draw->published = true;
        $draw->order_of_play_count = 3;

        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('toggle-schedule-publication', $html);
        $this->assertStringContainsString(route('draw.toggle.publish.schedule', 42), $html);
        $this->assertStringContainsString('Publish times', $html);
    }

    public function test_published_or_locked_draw_never_offers_delete_even_with_super_user_gate(): void
    {
        Gate::before(fn (?User $user) => true);
        foreach (['locked', 'published'] as $state) {
            $draw = $this->draw();
            $draw->$state = true;
            $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();
            $this->assertStringNotContainsString('btn-delete-draw', $html);
        }
    }

    public function test_published_draw_retains_unpublish_action_in_the_menu(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw();
        $draw->published = true;

        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('dropdown-item toggle-publish', $html);
        $this->assertStringContainsString('aria-label="Unpublish U/10 Boys"', $html);
        $this->assertStringContainsString('>Unpublish</span>', $html);
    }

    public function test_unauthorized_view_does_not_offer_mutations_or_diagnostics(): void
    {
        $html = view('backend.headOffice.partials.individual-draw-row', ['draw' => $this->draw()])->render();
        foreach (['btn-add-venues', 'draw-publish-button', 'btn-delete-draw', 'Engine diagnostics'] as $action) {
            $this->assertStringNotContainsString($action, $html);
        }
    }

    public function test_overview_has_accessible_status_filters_and_searchable_formats(): void
    {
        Gate::before(fn (?User $user) => true);
        $event = (new Event)->forceFill(['id' => 233, 'name' => 'Trial <event>']);
        $published = $this->draw();
        $published->forceFill(['id' => 43, 'published' => true]);
        $event->setRelation('draws', collect([$this->draw(true), $published]));

        $html = view('backend.headOffice.partials.individual-draw-overview', compact('event'))->render();

        $this->assertStringContainsString('Trial &lt;event&gt;', $html);
        $this->assertStringContainsString('data-draw-filter="" aria-pressed="true">All draws <span>2</span>', $html);
        $this->assertStringContainsString('data-draw-filter="0" aria-pressed="false"', $html);
        $this->assertStringContainsString('data-draw-filter="1" aria-pressed="false"', $html);
        $this->assertStringContainsString('Draft <span>1</span>', $html);
        $this->assertStringContainsString('Published <span>1</span>', $html);
        $this->assertStringContainsString('aria-live="polite">Showing 2 draws', $html);
        $this->assertStringContainsString('id="draw-select-all"', $html);
        $this->assertStringContainsString('id="schedule-selected"', $html);
        $this->assertStringContainsString('id="publish-selected-draws"', $html);
        $this->assertStringContainsString('id="unpublish-selected-draws"', $html);
        $this->assertStringContainsString('id="publish-selected-times"', $html);
        $this->assertStringContainsString('id="unpublish-selected-times"', $html);
        $this->assertStringContainsString('Schedule all draws & matches', $html);
        $this->assertStringContainsString('Print options', $html);
        $this->assertStringContainsString('data-bs-target="#drawSettingsModal"', $html);
        $this->assertStringContainsString('>Manage draw</a>', $html);
        $this->assertStringContainsString('data-format="Custom Monrad"', $html);
        $this->assertStringContainsString('id="draw-select-42"', $html);
        $this->assertStringContainsString('aria-label="Actions for U/10 Boys"', $html);
        $this->assertStringContainsString('<svg', $html);
    }

    public function test_unknown_format_is_explicit_without_guessing_a_workflow(): void
    {
        Gate::before(fn (?User $user) => true);
        $draw = $this->draw();
        $draw->setRelation('settings', null);
        $html = view('backend.headOffice.partials.individual-draw-row', compact('draw'))->render();

        $this->assertStringContainsString('Not specified', $html);
        $this->assertStringNotContainsString('Custom Monrad', $html);
        $this->assertStringContainsString(route('backend.event-venue-schedule.index', ['event' => 233, 'draw_ids' => [42]]), $html);
        $this->assertStringContainsString('Select a draw format before publishing', $html);
    }

    public function test_primary_draw_table_has_one_set_of_actions_and_keeps_category_creation_in_optional_panel(): void
    {
        Gate::before(fn (?User $user) => true);
        $event = (new Event)->forceFill(['id' => 233, 'name' => 'Trial event']);
        $draw = $this->draw();
        $draw->forceFill(['category_event_id' => 501, 'order_of_play_count' => 4]);
        $draw->setRelation('event', $event);
        $event->setRelation('draws', collect([$draw]));
        $categories = collect([501, 502])->map(function ($id) {
            $category = (new CategoryEvent)->forceFill(['id' => $id, 'eligible_draw_entries_count' => 12]);
            $category->setRelation('category', (new Category)->forceFill(['name' => 'Category '.$id]));

            return $category;
        });
        $event->setRelation('categoryEvents', $categories);
        $html = view('backend.headOffice.partials.individual-draw-overview', compact('event'))->render();
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//article[contains(@class,"draw-overview-row")]')->length);
        $this->assertSame(0, $xpath->query('//article[contains(@class,"draw-overview-row")]/ancestor::details')->length);
        $this->assertSame(1, $xpath->query('//button[contains(concat(" ",normalize-space(@class)," ")," toggle-publish ")]')->length);
        $this->assertSame(1, $xpath->query('//button[contains(concat(" ",normalize-space(@class)," ")," toggle-schedule-publication ")]')->length);
        $this->assertSame(1, $xpath->query('//details[@data-draw-categories and not(@open)]')->length);
        $this->assertSame(1, $xpath->query('//details[@data-draw-categories]//button[@data-create-category="502"]')->length);
        $this->assertSame(1, $xpath->query('//details[@data-draw-categories]//button[@data-create-category="501"]')->length);
        $this->assertStringContainsString('Add another draw', $html);
        $this->assertSame(0, $xpath->query('//details[@data-draw-categories]//*[@data-draw-guide-open]')->length);
        $this->assertStringContainsString('12 eligible players', $html);
        $this->assertStringContainsString('1 saved draw', $html);
        $this->assertStringContainsString('Manage event categories', $html);
    }

    public function test_empty_event_has_creation_guidance_without_unusable_filters(): void
    {
        Gate::before(fn (?User $user) => true);
        $event = (new Event)->forceFill(['id' => 233, 'name' => 'Empty event']);
        $event->setRelation('draws', collect());
        $html = view('backend.headOffice.partials.individual-draw-overview', compact('event'))->render();

        $this->assertStringContainsString('Create your first draw', $html);
        $this->assertStringContainsString('data-bs-target="#createDrawModal"', $html);
        $this->assertStringNotContainsString('id="draw-search"', $html);
        $this->assertStringNotContainsString('data-bs-target="#printAllDrawsModal"', $html);
    }
}
