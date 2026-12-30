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
