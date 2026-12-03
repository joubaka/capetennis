<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradSeedLayout;
use PHPUnit\Framework\TestCase;

class FlexibleMonradSeedLayoutTest extends TestCase
{
    public function test_only_verified_automatic_attribution_initializes_layout_and_established_marker_survives_manual_edits(): void
    {
        $draft = ['size' => 4, 'slots' => [], 'seeds' => [], 'placement_sources' => []];
        foreach (['aa' => 1, 'ab' => 4, 'ba' => 2, 'bb' => 3] as $path => $seed) {
            $draft['slots'][$path] = ['type' => 'player', 'id' => $seed];
            $draft['seeds'][$seed] = $seed;
            $draft['placement_sources'][$seed] = ['basis' => 'nomination', 'path' => $path, 'seed' => $seed];
        }
        $this->assertTrue(FlexibleMonradSeedLayout::applies($draft));
        $manual = $draft;
        $manual['placement_sources'][1]['basis'] = 'manual';
        $this->assertFalse(FlexibleMonradSeedLayout::applies($manual));
        $manual['seed_layout'] = true;
        $this->assertTrue(FlexibleMonradSeedLayout::applies($manual));
        unset($draft['seeds'], $draft['placement_sources']);
        $this->assertFalse(FlexibleMonradSeedLayout::applies($draft), 'Legacy paths never establish seed ranks or an automatic layout.');
    }
}
