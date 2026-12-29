<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\CategoryResult;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Player;
use App\Models\Registration;
use App\Services\Marketing\InstagramIndividualEventResults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstagramIndividualEventResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_individual_wrap_uses_saved_public_podium_places_and_keeps_ties_and_partners(): void
    {
        $eventTypeId = DB::table('eventtypes')->insertGetId(['type' => EventType::INDIVIDUAL, 'name' => 'Singles and doubles']);
        $event = Event::factory()->create(['eventType' => $eventTypeId, 'published' => true, 'results_published' => true]);
        $otherEvent = Event::factory()->create(['eventType' => $eventTypeId]);
        $boys = Category::factory()->create(['name' => 'U12 Boys']);
        $girls = Category::factory()->create(['name' => 'U12 Girls Doubles']);
        $boysDivision = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => $boys->id]);
        $girlsDivision = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => $girls->id]);
        $otherBoysDivision = CategoryEvent::factory()->create(['event_id' => $otherEvent->id, 'category_id' => $boys->id]);

        $this->savePlace($event, $boysDivision, 1, 'Oli');
        $this->savePlace($event, $boysDivision, 2, 'Noah');
        $this->savePlace($event, $boysDivision, 3, 'Leo');
        $this->savePlace($event, $boysDivision, 3, 'Liam');
        $this->savePlace($event, $boysDivision, 4, 'Fourth');
        $this->savePlace($event, $otherBoysDivision, 1, 'Other event');
        $conflicting = $this->savePlace($event, $boysDivision, 3, 'Conflicting');
        $this->addResult($event, $boysDivision, $conflicting, 5);
        $pair = $this->savePlace($event, $girlsDivision, 1, 'Mia', 'Ella');
        $this->addResult($event, $girlsDivision, $pair, 1);

        $results = app(InstagramIndividualEventResults::class);
        $this->assertSame([
            ['name' => 'U12 Boys', 'rows' => [
                ['place' => 1, 'name' => 'Oli Example'],
                ['place' => 2, 'name' => 'Noah Example'],
                ['place' => 3, 'name' => 'Leo Example'],
                ['place' => 3, 'name' => 'Liam Example'],
            ]],
            ['name' => 'U12 Girls Doubles', 'rows' => [
                ['place' => 1, 'name' => 'Mia Example / Ella Example'],
            ]],
        ], $results->divisions($event));

        $event->update(['results_published' => false]);
        $this->assertSame([], $results->divisions($event));
        $event->update(['results_published' => true, 'published' => false]);
        $this->assertSame([], $results->divisions($event));
    }

    private function savePlace(Event $event, CategoryEvent $division, int $place, string ...$firstNames): Registration
    {
        $registration = Registration::factory()->create();
        foreach ($firstNames as $firstName) {
            $registration->players()->attach(Player::factory()->create(['name' => $firstName, 'surname' => 'Example']));
        }
        CategoryEventRegistration::factory()->create(['category_event_id' => $division->id, 'registration_id' => $registration->id]);
        $this->addResult($event, $division, $registration, $place);

        return $registration;
    }

    private function addResult(Event $event, CategoryEvent $division, Registration $registration, int $place): void
    {
        CategoryResult::create([
            'event_id' => $event->id,
            'category_id' => $division->category_id,
            'registration_id' => $registration->id,
            'position' => $place,
        ]);
    }
}
