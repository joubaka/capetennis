<?php

namespace Tests\Feature;

use App\Models\{CategoryEvent, Draw, Event, EventConvenor, EventNomination, EventType, NoProfileTeamPlayer, Player, Team, TeamFixture, TeamPaymentOrder, TeamPlayer, TeamRegion, User};
use App\Services\TeamEventOverviewStats;
use App\Support\TeamEventDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Notification, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamEventDashboardPresentationTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $actor = User::factory()->create()->assignRole('admin');
        $type = EventType::forceCreate(['id' => 203, 'name' => 'Team', 'type' => EventType::TEAM]);
        $event = Event::factory()->create(['eventType' => $type->id, 'published' => false, 'results_published' => false]);
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $region = TeamRegion::create(['region_name' => 'Synthetic team region']);
        $event->regions()->attach($region);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $this->actingAs($actor);

        return [$event, $actor, $category, $region];
    }

    public function test_team_overview_keeps_canonical_rosters_competition_actions_and_read_only_state(): void
    {
        [$event, $actor, $category, $region] = $this->scenario();
        Mail::fake(); Queue::fake(); Notification::fake();
        $profile = Team::factory()->create(['category_event_id' => $category->id, 'region_id' => $region->id, 'noProfile' => false, 'num_team_members' => 2]);
        $imported = Team::factory()->create(['category_event_id' => $category->id, 'region_id' => $region->id, 'noProfile' => true, 'num_team_members' => 2]);
        TeamPlayer::create(['team_id' => $profile->id, 'player_id' => Player::factory()->create()->id, 'rank' => 1, 'pay_status' => 1]);
        $linked = Player::factory()->create();
        NoProfileTeamPlayer::create(['team_id' => $imported->id, 'player_profile' => $linked->id, 'name' => 'Imported', 'surname' => 'Player', 'rank' => 1, 'pay_status' => 0]);
        TeamPlayer::create(['team_id' => $imported->id, 'player_id' => $linked->id, 'rank' => 1, 'pay_status' => 1]);
        NoProfileTeamPlayer::create(['team_id' => $imported->id, 'name' => 'Imported', 'surname' => 'Reserve', 'rank' => 3, 'pay_status' => 0]);
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $complete = TeamFixture::create(['draw_id' => $draw->id, 'numSets' => 3, 'fixture_type' => 1, 'match_nr' => 1, 'scheduled_at' => '2026-12-12 08:00:00']);
        TeamFixture::create(['draw_id' => $draw->id, 'numSets' => 3, 'fixture_type' => 1, 'match_nr' => 2, 'scheduled_at' => null]);
        foreach ([1, 2] as $set) DB::table('team_fixture_results')->insert(['team_fixture_id' => $complete->id, 'set_nr' => $set, 'team1_score' => 6, 'team2_score' => 2]);
        $foreign = Event::factory()->create(['eventType' => $event->eventType]);
        TeamFixture::create(['draw_id' => Draw::factory()->create(['event_id' => $foreign->id])->id, 'numSets' => 1, 'match_nr' => 1, 'scheduled_at' => '2026-12-12 09:00:00']);
        $pending = TeamPaymentOrder::create(['event_id' => $event->id, 'team_id' => $profile->id, 'player_id' => Player::factory()->create()->id, 'pay_status' => false, 'created_at' => now()->subHours(2)]);
        $before = [$event->fresh()->getAttributes(), $pending->fresh()->getAttributes(), DB::table('team_players')->get()->toJson(), DB::table('team_fixtures')->get()->toJson()];
        $response = $this->get(route('admin.events.overview', $event))->assertOk()
            ->assertSee('data-team-dashboard', false)->assertDontSee('data-individual-dashboard', false)
            ->assertSee('data-bs-target="#event-overview-actions-'.$event->id.'"', false)
            ->assertSee('Event actions')
            ->assertSee('2 teams · 3 occupied roster places')->assertSee('1 draw · 2 team fixtures')
            ->assertSee('1 completed · 1 saved match time.')
            ->assertSee('Sources, drafts, sent campaigns and replacement settings are managed per region.')
            ->assertSee('id="sync-team-categories-btn"', false)
            ->assertSee("'X-CSRF-TOKEN': token", false)
            ->assertSee("confirm('Sync categories from teams for this event?')", false)
            ->assertSee('id="addExpenseModal"', false)
            ->assertSee("window.addEventListener('beforeprint'", false);
        foreach (['admin.events.teams', 'backend.team-selection.index', 'backend.event-communications.index', 'backend.event.clothing.index', 'headOffice.show', 'backend.event-venue-schedule.index', 'backend.selection-preview.show', 'admin.events.transactions'] as $route) {
            $this->assertStringContainsString(route($route, $event), html_entity_decode($response->getContent()));
        }
        $html = html_entity_decode($response->getContent());
        foreach (['players', 'order', 'campaigns'] as $tab) $this->assertStringContainsString('roster_tab='.$tab, $html);
        $this->assertLessThan(strpos($html, 'id="team-tournament-progress"'), strpos($html, 'Needs attention'));
        foreach (['Categories', 'Regions', 'Teams', 'Players', 'Draws Locked', 'Matches', 'Team Stats', '<summary>Setup tools</summary>'] as $label) $this->assertStringContainsString($label, $html);
        $this->assertSame($before, [$event->fresh()->getAttributes(), $pending->fresh()->getAttributes(), DB::table('team_players')->get()->toJson(), DB::table('team_fixtures')->get()->toJson()]);
        $this->assertDatabaseCount('team_selection_imports', 0);
        $this->assertDatabaseCount('team_selection_invitations', 0);
        $this->assertDatabaseCount('event_nominations', 0);
        Mail::assertNothingSent(); Queue::assertNothingPushed(); Notification::assertNothingSent();
        $this->get(route('admin.events.overview', $foreign))->assertForbidden();
        $this->assertSame(3, app(TeamEventOverviewStats::class)->for($event)['players']);
    }

    public function test_category_nomination_register_is_bounded_scoped_escaped_and_excludes_contacts_and_archives(): void
    {
        [$event, , $category] = $this->scenario();
        $players = Player::factory()->count(12)->create(['email' => 'private-nominee-contact@example.invalid', 'email_2' => 'extra-private-contact@example.invalid', 'cellNr' => 'PRIVATE-CELL']);
        foreach ($players as $player) EventNomination::create(['event_id' => $event->id, 'category_event_id' => $category->id, 'player_id' => $player->id]);
        EventNomination::create(['event_id' => $event->id, 'category_event_id' => $category->id, 'player_id' => null, 'nominee_name' => '<b>Fallback</b>', 'nominee_surname' => 'Nominee', 'nominee_email' => 'fallback-private@example.invalid']);
        $archived = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $category->id, 'player_id' => Player::factory()->create(['name' => 'ArchivedSecret'])->id]);
        DB::table('event_nominations')->where('id', $archived->id)->update(['archived_at' => now()]);
        $other = Event::factory()->create(['eventType' => $event->eventType]);
        $foreignCategory = CategoryEvent::factory()->create(['event_id' => $other->id]);
        foreach ([[$event->id, $foreignCategory->id], [$other->id, $category->id]] as [$eventId, $categoryId]) EventNomination::create(['event_id' => $eventId, 'category_event_id' => $categoryId, 'player_id' => Player::factory()->create(['name' => 'ForeignSecret'])->id]);
        $before = DB::table('event_nominations')->orderBy('id')->get()->toJson();
        $response = $this->get(route('admin.events.overview', [$event, 'per_page' => 1000]))->assertOk()
            ->assertViewHas('teamDashboard', fn ($data) => $data['nominations']->total() === 13 && $data['nominations']->count() === 10 && $data['nominations']->perPage() === 10)
            ->assertDontSee('private-nominee-contact@example.invalid')->assertDontSee('extra-private-contact@example.invalid')->assertDontSee('PRIVATE-CELL')->assertDontSee('fallback-private@example.invalid')
            ->assertDontSee('ForeignSecret')->assertDontSee('ArchivedSecret');
        $paginator = $response->viewData('teamDashboard')['nominations'];
        $this->assertArrayNotHasKey('email', $paginator->first()->player->getAttributes());
        $this->assertArrayNotHasKey('nominee_email', $paginator->first()->getAttributes());
        $this->assertNominationRows($response->getContent(), 10);
        $response = $this->get(route('admin.events.overview', [$event, 'team_nominations_page' => 2, 'per_page' => 1000]))->assertOk()
            ->assertViewHas('teamDashboard', fn ($data) => $data['nominations']->count() === 3)
            ->assertSee('&lt;b&gt;Fallback&lt;/b&gt; Nominee', false)->assertDontSee('<b>Fallback</b>', false)
            ->assertSee('id="team-category-nominations"', false);
        $document = new \DOMDocument; @$document->loadHTML($response->getContent()); $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//details[@id="team-category-nominations" and @open]')->length);
        $this->assertNominationRows($response->getContent(), 3);
        $this->assertSame($before, DB::table('event_nominations')->orderBy('id')->get()->toJson());
        $this->assertFalse((bool) $category->fresh()->nominations_published);
    }

    public function test_convenor_and_scorekeeper_keep_distinct_tools_and_neither_gets_private_nomination_names(): void
    {
        [$event, , $category] = $this->scenario();
        EventNomination::create(['event_id' => $event->id, 'category_event_id' => $category->id, 'player_id' => Player::factory()->create(['name' => 'PrivateNomineeName'])->id]);
        foreach (['convenor', 'score-keeper'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $actor = User::factory()->create()->assignRole($role);
            EventConvenor::create(['event_id' => $event->id, 'user_id' => $actor->id, 'role' => $role]);
            $this->actingAs($actor);
            $response = $this->get(route('admin.events.overview', $event))->assertOk()->assertDontSee('PrivateNomineeName')->assertDontSee('data-team-category-nominations', false);
            $data = $response->viewData('teamDashboard');
            $this->assertNull($data['nominations']);
            $this->assertSame($role === 'convenor', $data['can_manage_invitations']);
            $document = new \DOMDocument; @$document->loadHTML($response->getContent()); $xpath = new \DOMXPath($document);
            $this->assertSame($role === 'convenor' ? 1 : 0, $xpath->query('//section[@data-team-dashboard]//a[@href="'.route('backend.event-venue-schedule.index', $event).'"]')->length);
            $this->assertSame($role === 'convenor' ? 1 : 0, $xpath->query('//section[@data-team-dashboard]//a[@href="'.route('backend.event.clothing.index', $event).'"]')->length);
            // Sync retains its actual draw.create gate, independently of event.manage.
            $this->assertSame($actor->can('draw.create', $event), str_contains($response->getContent(), 'id="sync-team-categories-btn"'));
        }
    }

    public function test_team_panels_do_not_bleed_into_specialized_or_restricted_workspaces(): void
    {
        [$event, $actor] = $this->scenario();
        $stats = app(TeamEventOverviewStats::class)->for($event);
        $data = app(TeamEventDashboard::class)->forEvent($event, $actor, $stats);
        foreach ([['rosterOnly' => true], ['eventWorkspaceRegionalOnly' => true]] as $context) {
            $html = view('backend.event.team.progress', ['event' => $event, 'dashboard' => $data] + $context)->render();
            $this->assertStringNotContainsString('data-team-dashboard', $html);
            $html = view('backend.event.team.nominations', ['event' => $event, 'teamDashboard' => $data] + $context)->render();
            $this->assertStringNotContainsString('team-category-nominations', $html);
        }
        foreach ([[EventType::TEAM, 'masters'], [EventType::TEAM, 'interprovincial-trials'], [EventType::CAMP, 'camp'], [EventType::INDIVIDUAL, 'individual']] as [$family, $code]) {
            $event->setRelation('eventTypeModel', (new EventType)->forceFill(['type' => $family, 'code' => $code, 'name' => 'Specialized']));
            $this->assertNull(app(TeamEventDashboard::class)->forEvent($event, $actor, $stats));
        }
        $event->unsetRelation('eventTypeModel');
        $otherActor = User::factory()->create();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(TeamEventDashboard::class)->forEvent($event, $otherActor, $stats);
    }

    public function test_team_without_regions_explains_clothing_setup_without_linking_to_an_unavailable_catalogue(): void
    {
        [$event] = $this->scenario();
        $event->regions()->detach();
        $response = $this->get(route('admin.events.overview', $event))->assertOk()
            ->assertSee('Add an event region in Teams setup before configuring clothing.')
            ->assertSee('roster_tab=regions', false);
        $document = new \DOMDocument; @$document->loadHTML($response->getContent()); $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//section[@data-team-dashboard]//a[@href="'.route('backend.event.clothing.index', $event).'"]')->length);
    }

    private function assertNominationRows(string $html, int $expected): void
    {
        $document = new \DOMDocument; @$document->loadHTML($html); $xpath = new \DOMXPath($document);
        $this->assertSame($expected, $xpath->query('//table[@data-team-category-nominations]/tbody/tr')->length);
    }
}
