<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradScoreValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FlexibleMonradScoreValidatorTest extends TestCase
{
    public function test_legacy_decider_reaches_ten_then_stops_at_the_first_two_point_margin(): void
    {
        $validator = new FlexibleMonradScoreValidator();
        foreach ([[10,0],[10,8],[33,31],[79,77],[1001,999]] as $points) {
            foreach ([$points,array_reverse($points)] as $third) $validator->validate([[6,4],[4,6],$third],3);
        }
        foreach ([[10,9],[12,8],[20,10],[79,76],[9,7]] as $third) {
            try {
                $validator->validate([[6,4],[4,6],$third],3);
                $this->fail('A nonterminal deciding tiebreak was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('sets',$exception->errors());
            }
        }
    }
}
