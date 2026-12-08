<?php

namespace App\Support;

use App\Models\Event;
use App\Models\EventType;

/** Display copy only. Stored names, codes and IDs still own workflow identity. */
final class EventSetupPresentation
{
    /** Simplified choices only; every stored ID remains available in Advanced. */
    public static function selectorOptions(iterable $types): array
    {
        $families = [
            'individual' => ['label' => 'Individual tournament', 'preferred' => 1],
            'team' => ['label' => 'Team tournament', 'preferred' => 3],
            'selection' => ['label' => 'Selection trials — nominations and roster', 'preferred' => 5],
            'interprovincial' => ['label' => 'Interprovincial trials — nominations and invitations', 'preferred' => 13],
            'masters' => ['label' => 'Masters — qualification and invitations', 'preferred' => 14],
            'camp' => ['label' => 'Tennis camp', 'preferred' => 2],
            'parent-child' => ['label' => 'Parent–child doubles', 'preferred' => 9],
        ];
        $candidates = []; $ids = [];
        foreach ($types as $type) {
            $id = (int) $type->id;
            $ids[] = $id;
            $event = (new Event)->forceFill(['eventType' => $id]);
            $event->setRelation('eventTypeModel', $type);
            $family = match (true) {
                $event->isInterprovincialTrials() => 'interprovincial',
                $event->isMasters() => 'masters',
                $event->isCamp() => 'camp',
                $event->isTeam() || EventTypePresentation::template($event) === 'team' => 'team',
                EventTypePresentation::template($event) === 'cavaliers_trials' => 'selection',
                EventTypePresentation::template($event) === 'parentChildDoubles' => 'parent-child',
                $id === 1 => 'individual',
                default => 'advanced',
            };
            if ($family !== 'advanced') $candidates[$family][] = $id;
        }
        $membership = array_fill_keys($ids, 'advanced');
        foreach ($families as $key => &$family) {
            $available = $candidates[$key] ?? [];
            if (! $available) { unset($families[$key]); continue; }
            $default = in_array($family['preferred'], $available, true) ? $family['preferred'] : $available[0];
            // School and Platteland team choices are presets, not separate families.
            $family['ids'] = $key === 'team'
                ? array_values(array_unique(array_merge([$default], array_intersect([3, 4, 7, 8], $available))))
                : [$default];
            $family['default'] = $default;
            unset($family['preferred']);
            foreach ($family['ids'] as $id) $membership[$id] = $key;
        }
        unset($family);

        return ['families' => $families, 'membership' => $membership];
    }

    public static function forType(EventType $type): array
    {
        $event = (new Event)->forceFill(['eventType' => $type->id]);
        $event->setRelation('eventTypeModel', $type);

        return self::forEvent($event);
    }

    public static function forEvent(Event $event): array
    {
        $type = $event->eventTypeModel;
        $id = (int) $event->eventType;
        [$label, $description] = match (true) {
            $event->isInterprovincialTrials() => ['Interprovincial trials — nominations and invitations', 'Published nominees, invitations and confirmed participation, with a dedicated trials workflow.'],
            $event->isMasters() => ['Masters — qualification and invitations', 'Qualification, invitations and reserves with individual checkout.'],
            $event->isCamp() => ['Tennis camp', 'Camp registration with optional approved nominations and invitations. Admission is configured separately.'],
            $event->isTeam() || EventTypePresentation::template($event) === 'team' => [match ($id) {
                4 => 'High-school team tournament',
                7 => 'Platteland — primary-school teams',
                8 => 'Platteland — high-school teams',
                default => 'Team tournament — rosters and fixtures',
            }, 'Team selection, rosters, team fixtures and results, with the applicable team registration workflow.'],
            EventTypePresentation::template($event) === 'cavaliers_trials' => ['Selection trials — nominations and roster', 'Category nominations, a private selection roster and individual competition. Registration eligibility follows the event’s admission rules.'],
            EventTypePresentation::template($event) === 'parentChildDoubles' => ['Parent–child doubles', 'Parent–child pair registration and doubles competition.'],
            in_array($id, [1, 6], true) => [$id === 6 ? 'Individual tournament — direct registration (legacy)' : 'Individual tournament — direct registration', 'Direct player registration, categories, individual draws and results. No nomination workflow.'.($id === 6 ? ' This preserves the existing Individual PDF setup.' : '')],
            $id !== 12 && (int) $type?->type === EventType::INDIVIDUAL => ['Individual event — existing setup', 'Individual competition using its existing event tools. Review its registration and draw options before using this setup for a new event.'],
            default => [($type?->name ?: 'Unknown event setup').' (legacy setup)', 'Existing event tools. Review this setup before using it for a new event; its workflow has not been reclassified.'],
        };

        return compact('label', 'description');
    }
}
