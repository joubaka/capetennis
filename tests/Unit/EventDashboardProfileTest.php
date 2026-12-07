<?php

namespace Tests\Unit;

use App\Models\{Event, EventType};
use App\Support\{EventCapabilities, EventDashboardProfile};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EventDashboardProfileTest extends TestCase
{
    #[DataProvider('profiles')]
    public function test_profiles_describe_existing_workflows_without_reclassifying_them(int $id, ?int $family, ?string $code, string $name, string $expected): void
    {
        $event = (new Event)->forceFill(['eventType' => $id, 'name' => 'Masters Trials camp tournament']);
        $event->setRelation('eventTypeModel', $family === null && $name === '' && $code === null ? null
            : (new EventType)->forceFill(['id' => $id, 'type' => $family, 'code' => $code, 'name' => $name]));
        $event->syncOriginal();
        $before = $event->getAttributes();
        $profile = EventDashboardProfile::forEvent($event);

        $this->assertSame($expected, $profile->key);
        $this->assertSame($before, $event->getAttributes());
        $this->assertFalse($event->isDirty());
        $this->assertSame(in_array($id, [10, 11, 12], true), $profile->legacyWorkspace);
        $this->assertSame([
            'nominations' => EventCapabilities::nominations($event),
            'invitations' => EventCapabilities::invitations($event),
            'clothing' => EventCapabilities::clothing($event),
            'team_payments' => EventCapabilities::teamPayments($event),
        ], $profile->capabilities);
    }

    public static function profiles(): array
    {
        return [
            'ordinary individual' => [6, 1, null, 'Individual', 'individual'],
            'arbitrary individual family' => [203, 1, null, 'Individual', 'individual'],
            'team' => [3, 2, null, 'Team', 'team'],
            'school team' => [4, 2, null, 'Schools', 'team'],
            'platteland team' => [7, 2, null, 'Platteland', 'team'],
            'platteland schools' => [8, 2, null, 'Platteland schools', 'team'],
            'camp' => [2, 3, null, 'Camp', 'camp'],
            'legacy camp name' => [2, 0, null, 'Camp', 'camp'],
            'masters code' => [14, 1, 'masters', 'Masters', 'masters'],
            'masters overrides team' => [3, 2, 'masters', 'Team', 'masters'],
            'trials overrides team' => [3, 2, 'interprovincial-trials', 'Team', 'trials'],
            'trials type name' => [13, 1, null, 'Interpro Trials', 'trials'],
            'cavaliers adapter' => [5, 1, null, 'Trials', 'trials'],
            'team overrides cavaliers legacy' => [5, 2, null, 'Team', 'team'],
            'camp overrides cavaliers legacy' => [5, 3, null, 'Camp', 'camp'],
            'team overrides masters legacy' => [14, 2, null, 'Team', 'team'],
            'camp overrides masters legacy' => [14, 3, null, 'Camp', 'camp'],
            'legacy interpro not trials' => [13, 1, null, 'Interpro', 'individual'],
            'missing legacy interpro' => [13, null, null, '', 'unknown'],
            'missing legacy masters' => [14, null, null, '', 'unknown'],
            'legacy individual' => [1, null, null, '', 'individual'],
            'legacy team' => [3, null, null, '', 'team'],
            'parent child' => [9, 1, null, 'Parent child', 'individual'],
            'legacy tournament tools' => [10, null, null, '', 'unknown'],
            'legacy overberg tools' => [11, 1, null, 'Individual', 'individual'],
            'legacy school tools' => [12, 1, null, 'Individual', 'individual'],
            'unknown zero' => [0, null, null, '', 'unknown'],
            'unknown arbitrary' => [203, 0, null, 'Other', 'unknown'],
        ];
    }
}
