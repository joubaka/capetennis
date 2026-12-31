<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InstagramGrowthSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InstagramGrowthDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_follow_links_only_redirect_to_cape_tennis_and_count_real_get_requests_by_placement(): void
    {
        $url = route('instagram-growth.follow', 'poster');
        $destination = 'https://www.instagram.com/capetennis1/';
        $this->get('/ig/unknown')->assertNotFound();
        $this->head($url)->assertRedirect($destination);
        $this->get($url, ['Purpose' => 'prefetch'])->assertRedirect($destination);
        $this->get($url, ['User-Agent' => 'facebookexternalhit/1.1'])->assertRedirect($destination);
        $this->assertDatabaseCount('instagram_placement_clicks', 0);

        $this->get($url.'?url=https://example.org')->assertRedirect($destination)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($url)->assertRedirect($destination);
        $this->get(route('instagram-growth.follow', 'email'))->assertRedirect($destination);
        $this->assertDatabaseCount('instagram_placement_clicks', 2);
        $this->assertDatabaseHas('instagram_placement_clicks', ['placement' => 'poster', 'clicks' => 2]);
        $this->assertDatabaseHas('instagram_placement_clicks', ['placement' => 'email', 'clicks' => 1]);
    }

    public function test_dashboard_combines_legacy_home_clicks_with_recent_placements_only(): void
    {
        config(['instagram.username' => 'capetennis1']);
        $this->post(route('instagram-growth.click'))->assertNoContent();
        $this->get(route('instagram-growth.follow', 'home'))->assertRedirect();
        $this->get(route('instagram-growth.follow', 'results'))->assertRedirect();
        foreach ([6, 7] as $age) {
            DB::table('instagram_placement_clicks')->insert([
                'click_date' => today('Africa/Johannesburg')->subDays($age)->toDateString(),
                'placement' => 'pdf', 'clicks' => $age,
            ]);
        }
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->get(route('superadmin.marketing.growth.index'))->assertOk()
            ->assertViewHas('clicks', 9)
            ->assertViewHas('placements', fn ($rows) => $rows->take(3)->all() === [
                'Tournament PDF' => 6, 'Homepage' => 2, 'Tournament results' => 1,
            ])
            ->assertSeeInOrder(['Tournament PDF', 'Homepage', 'Tournament results', 'Placements with no clicks'])
            ->assertSee('automated previews');
    }

    public function test_history_is_private_and_refresh_is_explicit(): void
    {
        Http::preventStrayRequests();
        config(['instagram.username' => 'capetennis1']);
        $url = route('superadmin.marketing.growth.index');
        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->get($url)->assertOk()->assertSee('first follower count');
        $this->mock(InstagramGrowthSync::class)->shouldReceive('run')->once()->andReturn(true);
        $this->post($url)->assertRedirect($url);
        Http::assertNothingSent();
    }

    public function test_daily_clicks_and_exact_week_comparison(): void
    {
        config(['instagram.username' => 'capetennis1']);
        $this->post(route('instagram-growth.click'))->assertNoContent();
        $this->post(route('instagram-growth.click'))->assertNoContent();
        $this->assertDatabaseHas('instagram_growth_clicks', ['clicks' => 2]);
        $today = today('Africa/Johannesburg');
        $posts = collect([5, 17])->map(fn ($reach) => [
            'id' => (string) $reach, 'media_type' => 'IMAGE', 'timestamp' => null,
            'reach' => $reach, 'permalink' => null,
        ]);
        foreach ([0 => 44, 6 => 31, 7 => 32] as $offset => $followers) {
            DB::table('instagram_growth_snapshots')->insert([
                'username' => 'capetennis1', 'snapshot_date' => $today->copy()->subDays($offset)->toDateString(),
                'followers' => $followers, 'posts' => $posts->toJson(),
            ]);
        }
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->get(route('superadmin.marketing.growth.index'))->assertOk()
            ->assertSee('+12')->assertViewHas('clicks', 2)->assertSeeInOrder(['#17', '#5']);
        DB::table('instagram_growth_snapshots')->where('followers', 32)->delete();
        $this->get(route('superadmin.marketing.growth.index'))->assertViewHas('change', fn ($value) => $value === null);
    }
}
