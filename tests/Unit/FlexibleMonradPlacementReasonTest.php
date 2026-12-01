<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradPlacement;
use PHPUnit\Framework\TestCase;

class FlexibleMonradPlacementReasonTest extends TestCase
{
    public function test_only_known_canonical_snapshot_reasons_are_projected_as_safe_codes(): void
    {
        $cases = [
            'Ability update pending. A saved snapshot is not yet available.' => 'missing_snapshot',
            'Ability update pending: the saved calculation uses an earlier policy.' => 'policy_changed',
            'Ability update pending: the saved snapshot is unreadable.' => 'unreadable_snapshot',
            'Saved ability estimates are withheld because their source publication or context changed.' => 'publication_changed',
            'Player ratings are temporarily unavailable. Please try again later or contact Cape Tennis.' => 'read_budget',
            'Unexpected diagnostic text must never be copied to the page.' => 'unavailable',
            '' => null,
        ];
        foreach ($cases as $reason => $expected) $this->assertSame($expected, FlexibleMonradPlacement::snapshotIssue($reason));
        $this->assertNull(FlexibleMonradPlacement::snapshotIssue(null));
    }
}
