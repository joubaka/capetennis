<?php

namespace App\Support;

use App\Models\Event;
use App\Models\EventType;

/** Read-only workspace presentation. Never use a dashboard profile to authorize an action. */
final readonly class EventDashboardProfile
{
    private function __construct(
        public string $key,
        public string $label,
        public string $description,
        public bool $legacyWorkspace,
        public array $capabilities,
    ) {}

    public static function forEvent(Event $event): self
    {
        $family = (int) $event->eventTypeModel?->type;
        $legacy = (int) $event->eventType;
        [$key, $label, $description] = match (true) {
            $event->isInterprovincialTrials() => ['trials', 'Interprovincial Trials', 'Nominations, invitations and confirmed participation.'],
            $event->isMasters() => ['masters', 'Masters', 'Qualification, invitations, reserves and competition.'],
            $event->isTeam() => ['team', 'Team tournament', 'Team selection, rosters, fixtures and results.'],
            $event->isCamp() => ['camp', 'Camp', 'Camp admission, approved nominations and participants.'],
            EventTypePresentation::template($event) === 'cavaliers_trials' => ['trials', 'Cavaliers Trials', 'Category nominations, the private roster and competition.'],
            $family === EventType::INDIVIDUAL => ['individual', 'Individual tournament', 'Entries, draws, match times and results.'],
            !$family && in_array($legacy, [1, 6, 9], true) => ['individual', 'Individual tournament', 'Entries, draws, match times and results.'],
            !$family && in_array($legacy, [3, 7], true) => ['team', 'Team tournament', 'Existing team workspace and competition tools.'],
            default => ['unknown', 'Existing event workspace', 'Use the existing event tools. The stored event format has not been changed.'],
        };

        return new self($key, $label, $description, in_array($legacy, [10, 11, 12], true), [
            'nominations' => EventCapabilities::nominations($event),
            'invitations' => EventCapabilities::invitations($event),
            'clothing' => EventCapabilities::clothing($event),
            'team_payments' => EventCapabilities::teamPayments($event),
        ]);
    }
}
