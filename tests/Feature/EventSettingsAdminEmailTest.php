<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventSettingsAdminEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_selector_uses_minimal_labels_and_preserves_linked_accounts(): void
    {
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $viewer = User::factory()->create()->assignRole('super-user');
        DB::table('eventtypes')->insert([
            'id' => 1,
            'name' => 'Individual',
            'type' => EventType::INDIVIDUAL,
        ]);
        $event = Event::factory()->create();
        $linked = User::factory()->create([
            'name' => 'Shared <Admin> Name',
            'email' => 'linked@example.test',
        ]);
        $unlinked = User::factory()->create([
            'name' => 'Shared <Admin> Name',
            'email' => 'unlinked@example.test',
        ]);
        $event->admins()->attach($linked->id);

        $response = $this->actingAs($viewer)
            ->get(route('admin.events.settings', $event))
            ->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);

        $linkedOption = $xpath->query('//select[@name="admins"]/option[@value="'.$linked->id.'"]')->item(0);
        $this->assertNotNull($linkedOption);
        $this->assertSame($linked->name.' (#'.$linked->id.')', trim($linkedOption->textContent));
        $this->assertStringNotContainsString($linked->email, $linkedOption->textContent);
        $this->assertTrue($linkedOption->hasAttribute('selected'));
        $this->assertSame(0, $linkedOption->getElementsByTagName('admin')->length);

        $this->assertSame(
            0,
            $xpath->query('//select[@name="admins"]/option[@value="'.$unlinked->id.'"]')->length,
        );
        $this->actingAs($viewer)
            ->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'administrators', 'q' => $unlinked->name]))
            ->assertOk()->assertJsonCount(1, 'results')->assertJsonPath('results.0.id', $linked->id);
        // Director and age-convener lookup retain their existing contact-aware scope.
        $this->actingAs($viewer)
            ->getJson(route('admin.events.settings.users', ['event' => $event, 'q' => 'unlinked@example.test']))
            ->assertOk()
            ->assertJsonPath('results.0.id', $unlinked->id)
            ->assertJsonPath('results.0.text', $unlinked->name.' ('.$unlinked->email.')');
    }
}
