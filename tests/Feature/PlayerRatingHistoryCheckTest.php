<?php

namespace Tests\Feature;

use App\Services\Performance\{PlayerAbilityConsistentRead, PlayerHistoryProjectionStore, PlayerRatingHistoryFailure, PlayerRatingHistoryRefresh, PlayerRatingHistoryService, PlayerRatingHistoryStore, PlayerSharedAbilityService};
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PlayerRatingHistoryCheckTest extends TestCase
{
    public function test_check_validates_prospective_history_without_saving_or_changing_refresh_state(): void
    {
        $this->mock(PlayerAbilityConsistentRead::class)->shouldReceive('run')->once()->andReturnUsing(fn ($read) => $read());
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('calculate')->once()->andReturn(['as_of' => '2026-12-01']);
        $this->mock(PlayerSharedAbilityService::class)->shouldReceive('fingerprint')->once()->andReturn('synthetic');
        $store = $this->mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('checkReplacement')->once()->with(['as_of' => '2026-12-01'], 'synthetic')->andReturn(1234);
        $store->shouldNotReceive('replace');
        $refresh = $this->mock(PlayerRatingHistoryRefresh::class);
        foreach (['running', 'completed', 'failed'] as $method) $refresh->shouldNotReceive($method);
        $this->mock(PlayerHistoryProjectionStore::class)->shouldNotReceive('replace')->shouldNotReceive('invalidate');
        $this->artisan('player-rating-history:refresh', ['--check' => true])
            ->expectsOutput('{"check_only":true,"storable":true,"as_of":"2026-12-01","bytes":1234,"max_bytes":20971520}')
            ->assertSuccessful();
    }

    public function test_check_reports_safe_failure_without_raw_exception_or_refresh_mutation(): void
    {
        $this->mock(PlayerAbilityConsistentRead::class)->shouldReceive('run')->once()->andThrow(new \RuntimeException('private sentinel source detail'));
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('calculate');
        $this->mock(PlayerSharedAbilityService::class)->shouldNotReceive('fingerprint');
        $this->mock(PlayerRatingHistoryStore::class)->shouldNotReceive('replace')->shouldNotReceive('checkReplacement');
        $refresh = $this->mock(PlayerRatingHistoryRefresh::class);
        foreach (['running', 'completed', 'failed'] as $method) $refresh->shouldNotReceive($method);
        Log::spy();
        $this->artisan('player-rating-history:refresh', ['--check' => true])
            ->expectsOutput('{"check_only":true,"storable":false,"reason":"history_build_failed"}')->assertFailed();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_failure_codes_distinguish_known_limit_source_and_solver_failures(): void
    {
        foreach (['History exceeds storage limit.' => 'history_storage_limit',
            'History sources changed during calculation.' => 'history_sources_changed',
            'Monthly history model did not converge for private-cohort at private-date.' => 'history_model_not_converged',
            'private sentinel' => 'history_build_failed'] as $message => $reason) {
            $this->assertSame($reason, PlayerRatingHistoryFailure::reason(new \RuntimeException($message)));
        }
    }
}
