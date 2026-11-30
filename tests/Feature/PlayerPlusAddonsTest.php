<?php

namespace Tests\Feature;

use App\Models\{SiteSetting, User};
use App\Services\{PlayerPlusAddons, SettingsMutationService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Mail};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerPlusAddonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake();
        foreach (PlayerPlusAddons::DEFINITIONS as $definition) config([$definition['config'] => false]);
    }

    private function admin(): User
    {
        Role::findOrCreate('super-user', 'web');
        return User::factory()->create()->assignRole('super-user');
    }

    public function test_routes_are_super_user_only(): void
    {
        $url = route('superadmin.player-plus.addons');
        $this->get($url)->assertRedirect();
        foreach (['admin', 'convenor', 'regional-manager'] as $role) {
            Role::findOrCreate($role, 'web');
            $user = User::factory()->create()->assignRole($role);
            $this->actingAs($user)->get($url)->assertForbidden();
            $this->patch($url, ['addon' => 'morning_digest', 'enabled' => '1'])->assertForbidden();
        }
        $this->assertDatabaseMissing('site_settings', ['key' => PlayerPlusAddons::settingKey('morning_digest')]);
    }

    public function test_page_lists_registered_features_without_sending_or_changing_settings(): void
    {
        $response = $this->actingAs($this->admin())->get(route('superadmin.player-plus.addons'))->assertOk()
            ->assertSee('Morning email digest')->assertSee('Entered-event updates')
            ->assertSee('Draw publication notices (legacy)')->assertSee('Blocked')->assertSee('Use server default');
        if (getenv('CT_PLUS_ADDONS_QA_HTML') === '1') {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing'));
            file_put_contents(storage_path('framework/testing/player-plus-addons.html'), $response->getContent());
        }
        $this->assertDatabaseMissing('site_settings', ['key' => PlayerPlusAddons::settingKey('event_updates')]);
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_saved_preferences_are_audited_and_cannot_override_environment_permissions(): void
    {
        $user = $this->admin();
        $url = route('superadmin.player-plus.addons.update');
        $gate = app(PlayerPlusAddons::class);
        foreach (PlayerPlusAddons::DEFINITIONS as $key => $definition) {
            $this->assertFalse($gate->enabled($key));
            $this->actingAs($user)->patch($url, ['addon' => $key, 'enabled' => '1'])->assertRedirect();
            $this->assertFalse($gate->enabled($key));
            config([$definition['config'] => true]);
            $this->assertTrue($gate->enabled($key));
            $this->patch($url, ['addon' => $key, 'enabled' => '0'])->assertRedirect();
            $this->assertFalse($gate->enabled($key));
            $this->assertDatabaseHas('audit_events', ['action' => 'settings.updated', 'actor_id' => $user->id]);
        }
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_unset_preferences_preserve_existing_explicit_environment_activation_and_fresh_disables(): void
    {
        $gate = app(PlayerPlusAddons::class);
        config(['plus_event_updates.delivery_enabled' => true]);
        $this->assertTrue($gate->enabled('event_updates'));
        SiteSetting::set(PlayerPlusAddons::settingKey('event_updates'), '0');
        $this->assertFalse($gate->enabled('event_updates'));
        SiteSetting::where('key', PlayerPlusAddons::settingKey('event_updates'))->update(['value' => '1']);
        $this->assertTrue($gate->enabled('event_updates'));
        SiteSetting::where('key', PlayerPlusAddons::settingKey('event_updates'))->update(['value' => 'invalid']);
        $this->assertFalse($gate->enabled('event_updates'));
    }

    public function test_validation_rejects_arbitrary_setting_names_and_non_boolean_values(): void
    {
        $this->actingAs($this->admin());
        $url = route('superadmin.player-plus.addons.update');
        $this->patchJson($url, ['addon' => 'registration_open', 'enabled' => '1'])->assertUnprocessable();
        $this->patchJson($url, ['addon' => 'morning_digest', 'enabled' => 'yes'])->assertUnprocessable();
        $this->assertDatabaseMissing('site_settings', ['key' => PlayerPlusAddons::settingKey('morning_digest')]);
    }

    public function test_settings_service_also_rejects_invalid_addon_values(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(SettingsMutationService::class)->apply($this->admin(), [PlayerPlusAddons::settingKey('morning_digest') => ['value' => 'yes', 'group' => SiteSetting::GROUP_GENERAL]]);
    }

    public function test_catalogue_reports_legacy_suppression_even_when_its_switch_is_enabled(): void
    {
        config(['publication_notifications.delivery_enabled' => true]);
        $item = app(PlayerPlusAddons::class)->catalogue()['draw_notifications'];
        $this->assertTrue($item['enabled']);
        $this->assertTrue($item['superseded']);
        $this->actingAs($this->admin())->get(route('superadmin.player-plus.addons'))->assertOk()->assertSee('Superseded — delivery suppressed');
    }

    public function test_missing_settings_table_fails_closed_and_catalogue_remains_available(): void
    {
        \Illuminate\Support\Facades\Schema::partialMock()->shouldReceive('hasTable')->with('site_settings')->andReturn(false);
        config(['plus_morning_digest.delivery_enabled' => true]);
        $gate = app(PlayerPlusAddons::class);
        $this->assertFalse($gate->enabled('morning_digest'));
        $this->assertFalse($gate->catalogue()['morning_digest']['settings_ready']);
        $this->assertFalse($gate->catalogue()['morning_digest']['schema_ready']);
    }
}
