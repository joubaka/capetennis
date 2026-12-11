<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventAdminLoginRedirectTest extends TestCase
{
    use RefreshDatabase;

    public static function nominationResponseDestinations(): array
    {
        $destinations = ['camp-id' => ['camp.nominee.decline.preview',[123,456]],
            'camp-invitation' => ['camp.invitation.decline.preview',['fictional-private-invitation-token']],
            'cavaliers' => ['cavaliers.nominations.decline',[252,123,456]]];
        $cases = [];
        foreach ($destinations as $key => [$name,$parameters]) foreach ([false,true] as $twoFactor) $cases[$key.($twoFactor?'-2fa':'-normal')] = [$name,$parameters,$twoFactor];
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nominationResponseDestinations')]
    public function test_nomination_decline_returns_to_exact_safe_preview_after_normal_or_two_factor_login(string $name, array $parameters, bool $twoFactor): void
    {
        $user = $twoFactor ? $this->twoFactorUser('nomination-response-recovery') : User::factory()->create();
        $destination = route($name,$parameters,false);
        $response = $this->withSession(['url.intended'=>url($destination)])->post('/login',['email'=>$user->email,'password'=>'password']);
        if ($twoFactor) {
            $response->assertRedirect(route('two-factor.login'));
            $this->post(route('two-factor.login'),['recovery_code'=>'nomination-response-recovery'])->assertRedirect($destination);
        } else $response->assertRedirect($destination);
        $this->assertAuthenticatedAs($user); $this->assertFalse(session()->has('url.intended'));
        $this->assertSame($name,app('router')->getRoutes()->match(\Illuminate\Http\Request::create($destination,'GET'))->getName());
        $this->assertDatabaseCount('camp_nominees',0); $this->assertDatabaseCount('event_nominations',0); $this->assertDatabaseCount('registration_orders',0);
    }

    public function test_event_admin_returns_to_the_gated_event_settings_instead_of_dashboard(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create();
        EventAdmin::create(['user_id' => $user->id, 'event_id' => $event->id]);
        $destination = route('admin.events.settings', $event).'?tab=scoring';

        $this->get($destination)->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', $destination);
        $this->get(route('login'))->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/backend/event/'.$event->id.'/settings?tab=scoring');
    }

    public function test_super_user_returns_to_gated_player_rating_after_two_factor_login(): void
    {
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $user = $this->twoFactorUser('admin-rating-recovery')->assignRole('super-user');
        $player = Player::factory()->create();
        $destination = route('my.tennis.rating', $player).'?pool=standard';

        $this->get($destination)->assertRedirect(route('login'));
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login'), ['recovery_code' => 'admin-rating-recovery'])
            ->assertRedirect('/my-tennis/players/'.$player->id.'/rating?pool=standard');
        $this->assertAuthenticatedAs($user);
        $this->assertFalse(session()->has('url.intended'));
    }

    public function test_login_return_pages_do_not_bypass_event_authorization(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create();
        $destination = route('admin.events.settings', $event);

        $this->get($destination)->assertRedirect(route('login'));
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/backend/event/'.$event->id.'/settings');
        $this->get($destination)->assertForbidden();
    }

    public function test_login_destinations_include_reviewed_gated_pages_but_exclude_payment_handoff(): void
    {
        $destinations = app(\App\Support\Auth\PostLoginDestination::class);
        foreach ([
            '/backend/event/123/settings',
            '/backend/event/123/overview',
            '/backend/draw/roundrobin/123',
            route('backend.event-venue-schedule.index', 123, false),
            '/backend/player-performance/players/123',
            '/my-tennis/players/123/rating',
            '/my-tennis/players/123/event-ratings',
            '/player-plus/players/123',
            '/team-selection/invitations/123',
        ] as $path) {
            $this->assertTrue($destinations->isAllowedDestination($path), $path);
        }

        $this->assertFalse($destinations->isAllowedDestination(route('team.payment.payfast', [123, 456, 789], false)));
        $this->assertFalse($destinations->isAllowedDestination('/login'));
        $this->assertFalse($destinations->isAllowedDestination('/missing-login-destination'));
    }

    public function test_player_specific_my_tennis_link_survives_normal_login(): void
    {
        $user = User::factory()->create();
        $this->get('/my-tennis?player=123')->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/my-tennis?player=123');
    }

    public function test_player_specific_my_tennis_link_survives_two_factor_login(): void
    {
        $user = $this->twoFactorUser('profile-recovery');
        $this->get('/my-tennis?player=123')->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login'), ['recovery_code' => 'profile-recovery'])
            ->assertRedirect('/my-tennis?player=123');
    }

    public function test_login_returns_to_same_site_referrer_with_query_string(): void
    {
        $user = User::factory()->create();
        $this->from(url('/events?status=open'))->get('/login')->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/events?status=open');
    }

    public function test_absolute_same_site_intended_destination_wins_over_referrer(): void
    {
        $user = User::factory()->create();
        $this->withSession(['url.intended' => url('/events?continue=1')])
            ->from(url('/'))->get('/login')->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/events?continue=1');
    }

    public function test_external_referrer_is_not_a_login_destination(): void
    {
        $user = User::factory()->create();
        $this->from('https://evil.example/events')->get('/login')->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/');
    }

    public function test_event_admin_login_falls_back_to_work_hub(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create();
        EventAdmin::create(['user_id' => $user->id, 'event_id' => $event->id]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('backend.dashboard'));
    }

    public function test_ordinary_login_retains_home_fallback_and_intended_url_wins(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect('/');

        auth()->logout();

        $this->withSession(['url.intended' => '/events'])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
            ])->assertRedirect('/events');
    }

    public function test_super_user_login_falls_back_to_work_hub_without_event_assignment(): void
    {
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $user = User::factory()->create()->assignRole('super-user');

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('backend.dashboard'));
    }

    public function test_unsafe_intended_destinations_fall_back_but_safe_local_intended_path_works(): void
    {
        foreach (['https://evil.example/path', '//evil.example/path', '/%2F%2Fevil.example', '/%5Cevil', "/events\r\nX-Test: bad"] as $unsafe) {
            $user = User::factory()->create();
            $this->withSession(['url.intended' => $unsafe])
                ->post('/login', ['email' => $user->email, 'password' => 'password'])
                ->assertRedirect('/');
            auth()->logout();
        }

        $user = User::factory()->create();
        $this->withSession(['url.intended' => '/events?mine=1'])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/events?mine=1');
    }

    public function test_authenticated_login_page_uses_the_shared_safe_destination_rules(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/login?redirect=%2Fevents')->assertRedirect('/events');
        $this->actingAs($user)->get('/login?redirect=https%3A%2F%2Fevil.example')->assertRedirect('/');
    }

    public function test_safe_explicit_destination_survives_two_factor_session_regeneration(): void
    {
        $user = $this->twoFactorUser('recovery-code');

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '/events?after=2fa',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login'), [
            'recovery_code' => 'recovery-code',
        ])->assertRedirect('/events?after=2fa');

        $this->assertAuthenticatedAs($user);
    }

    public function test_two_factor_login_rejects_unsafe_intended_and_explicit_destinations(): void
    {
        $user = $this->twoFactorUser('first-recovery');

        $this->withSession(['url.intended' => 'https://evil.example/intended'])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
                'redirect' => '//evil.example/explicit',
            ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login'), [
            'recovery_code' => 'first-recovery',
        ])->assertRedirect('/');
    }

    public function test_json_two_factor_response_clears_stored_destinations(): void
    {
        $user = $this->twoFactorUser('json-recovery');

        $this->withSession(['url.intended' => '/events'])
            ->postJson('/login', [
                'email' => $user->email,
                'password' => 'password',
                'redirect' => '/events?json=1',
            ])
            ->assertOk()
            ->assertJsonPath('two_factor', true);

        $this->postJson(route('two-factor.login'), [
            'recovery_code' => 'json-recovery',
        ])->assertNoContent();

        $this->assertAuthenticatedAs($user);
        $this->assertFalse(session()->has('auth.post_login_redirect'));
        $this->assertFalse(session()->has('url.intended'));
    }

    public function test_legacy_state_changing_get_routes_are_never_login_destinations(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $roleUser = User::factory()->create()->assignRole('admin');
        $rolePath = '/backend/user/removeRole/'.$roleUser->id.'?role=admin';

        $this->post('/login', [
            'email' => $roleUser->email,
            'password' => 'password',
            'redirect' => $rolePath,
        ])->assertRedirect('/');
        $this->assertTrue($roleUser->fresh()->hasRole('admin'));

        auth()->logout();

        $profileUser = User::factory()->create();
        $player = Player::factory()->create();
        $profileUser->players()->attach($player->id);
        $pivotId = $profileUser->players()->firstOrFail()->pivot->id;
        $removeProfilePath = '/backend/player/removeProfileFromUser/'.$pivotId;

        $this->withSession(['url.intended' => $removeProfilePath])
            ->post('/login', [
                'email' => $profileUser->email,
                'password' => 'password',
            ])->assertRedirect('/');

        $this->assertDatabaseHas('user_players', ['id' => $pivotId]);
    }

    public function test_case_variant_login_attempts_share_one_throttle_bucket(): void
    {
        $user = User::factory()->create(['email' => 'mixed.case@example.test']);
        $key = 'mixed.case@example.test|127.0.0.1';
        RateLimiter::clear($key);

        foreach (range(1, 5) as $attempt) {
            $email = $attempt % 2 === 0 ? 'MIXED.CASE@EXAMPLE.TEST' : 'Mixed.Case@Example.Test';
            $this->post('/login', ['email' => $email, 'password' => 'wrong-password']);
        }

        $this->post('/login', [
            'email' => 'mixed.case@example.test',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_explicit_redirect_accepts_local_paths_and_rejects_protocol_relative_paths(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '/events?from=login',
        ])->assertRedirect('/events?from=login');

        auth()->logout();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '//evil.example/path',
        ])->assertRedirect('/');

        auth()->logout();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '/%2F%2Fevil.example/path',
        ])->assertRedirect('/');

        auth()->logout();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '/\\evil.example/path',
        ])->assertRedirect('/');

        auth()->logout();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'redirect' => '/%5C%5Cevil.example/path',
        ])->assertRedirect('/');
    }

    private function twoFactorUser(string $recoveryCode): User
    {
        $user = User::factory()->create();
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $user->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([$recoveryCode])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }
}
