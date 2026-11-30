<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, View};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DrawWorkspaceShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_draw_shell_keeps_general_navigation_under_app_menu_and_only_scoped_event_links(): void
    {
        $event = Event::factory()->create();
        $other = Event::factory()->create();
        foreach (['admin', 'super-user'] as $role) {
            $user = User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
            DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $user->id]);
            $this->actingAs($user);
            $html = View::make('layouts.sections.menu.horizontalMenu', [
                'drawWorkspaceShell' => true, 'drawWorkspaceEvent' => $event, 'showAdminHome' => true,
                'containerNav' => '',
            ])->render();
            $xpath = $this->xpath($html);
            $this->assertSame(1, $xpath->query('//li[@data-draw-app-menu]')->length);
            $this->assertSame(1, $xpath->query('//li[@data-draw-app-menu]//a[@href="'.route('backend.dashboard').'"]')->length);
            $this->assertSame(1, $xpath->query('//li[@data-draw-app-menu]//a[@href="'.route('rankings.index').'"]')->length);
            $this->assertSame($role === 'super-user' ? 1 : 0, $xpath->query('//li[@data-draw-app-menu]//a[@href="'.route('backend.events.create').'"][@class="menu-link"]')->length);
            $this->assertStringContainsString(route('headOffice.show', $event), $html);
            $this->assertStringContainsString(route('admin.events.overview', $event), $html);
            $this->assertStringNotContainsString(route('headOffice.show', $other), $html);
        }
    }

    public function test_draw_navbar_consolidates_attention_and_keeps_account_destinations_without_desktop_shortcuts(): void
    {
        $this->app->instance(\App\Services\Performance\PendingBankRefundCount::class, new class {
            public function count(): int { return 4; }
        });
        foreach (['admin', 'super-user'] as $role) {
            $user = User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
            $this->actingAs($user);
            $html = View::make('layouts.sections.navbar.navbar', [
                'navbarFull' => true, 'drawWorkspaceShell' => true, 'pendingBankRefundCount' => 4,
            ])->render();
            $xpath = $this->xpath($html);
            $this->assertSame(0, $xpath->query('//li[contains(@class,"mobile-navbar-action")]')->length);
            $this->assertSame($role === 'super-user' ? 1 : 0, $xpath->query('//li[@data-draw-attention]')->length);
            $this->assertSame($role === 'super-user' ? 1 : 0, $xpath->query('//li[@data-draw-attention]//a[@href="'.route('admin.refunds.bank.index').'"][@data-super-admin-only]')->length);
            $this->assertSame(1, $xpath->query('//a[@href="'.route('my.tennis').'"]')->length);
            $this->assertSame(1, $xpath->query('//a[@href="'.route('backend.email-issues').'"]')->length, 'Acknowledged email issue history remains reachable without unread alerts.');
            $this->assertStringContainsString(route('backend.dashboard', ['manage_players' => 1]).'#dashboard-account', $html);
        }
    }

    public function test_workspace_header_opts_into_contextual_shell_without_changing_public_or_other_backend_navigation(): void
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate('admin', 'web'));
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $user->id]);
        $this->actingAs($user);
        $this->get(route('draw.setup.show', $draw))->assertOk()->assertSee('data-draw-app-menu', false);
        $this->get(route('headOffice.show', $event))->assertOk()->assertDontSee('data-draw-app-menu', false);
        $this->get('/')->assertOk()->assertDontSee('data-draw-app-menu', false);
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertDatabaseCount('draw_groups', 0);
    }

    public function test_attention_counts_only_current_users_unread_email_issues(): void
    {
        $event = Event::factory()->create();
        $user = User::factory()->create();
        $other = User::factory()->create();
        foreach ([[$user, null], [$user, now()], [$other, null]] as $index => [$recipient, $readAt]) {
            DB::table('event_mail_issues')->insert([
                'event_id' => $event->id, 'user_id' => $recipient->id,
                'log_id' => $index + 1, 'kind' => 'failed', 'read_at' => $readAt,
            ]);
        }
        $this->actingAs($user);
        $html = View::make('layouts.sections.navbar.navbar', ['drawWorkspaceShell' => true])->render();
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//li[@data-draw-attention]//a[@href="'.route('backend.email-issues').'"]')->length);
        $this->assertSame('1', trim($xpath->query('//button[@id="draw-attention-toggle"]/span')->item(0)->textContent));
        $this->assertStringNotContainsString('Bank refunds', $html);
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        return new \DOMXPath($document);
    }
}
