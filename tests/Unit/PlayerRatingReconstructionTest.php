<?php

namespace Tests\Unit;

use App\Services\Performance\{BallRatingModel, PlayerAbilityConsistentRead, PlayerAbilitySnapshotStore, PlayerRatingReconstruction, PlayerSharedAbilityService};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Bus, File, Mail};
use Mockery;
use Tests\TestCase;

class PlayerRatingReconstructionTest extends TestCase
{
    private string $temporaryStorage;
    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->temporaryStorage = storage_path('framework/testing/reconstruction-'.bin2hex(random_bytes(6)));
        $this->app->useStoragePath($this->temporaryStorage);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00', 'Africa/Johannesburg'));
        Bus::fake(); Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->originalStorage);
        File::deleteDirectory($this->temporaryStorage);
        parent::tearDown();
    }

    private function fixture(?array $snapshot = null, string $cutoff = '2026-11-01'): PlayerRatingReconstruction
    {
        $ability = Mockery::mock(PlayerSharedAbilityService::class);
        $store = Mockery::mock(PlayerAbilitySnapshotStore::class);
        $reads = Mockery::mock(PlayerAbilityConsistentRead::class);
        $reads->shouldReceive('run')->andReturnUsing(fn ($callback) => $callback());
        $ability->shouldReceive('fingerprint')->andReturn('source-fingerprint');
        $ability->shouldReceive('calculateSnapshot')->with(Mockery::on(fn ($date) => $date->toDateString() === $cutoff && $date->timezoneName === 'Africa/Johannesburg'))->andReturn($snapshot ?? $this->snapshot());
        $store->shouldReceive('manifest')->andReturn(['fictional' => 'manifest']);
        $store->shouldReceive('published')->andReturn(true);
        $store->shouldReceive('archiveManifest')->andReturn(['fictional' => 'guard']);
        $store->shouldReceive('archivePublished')->andReturn(true);
        $store->shouldReceive('policyHash')->andReturn('policy-hash');
        $service = new PlayerRatingReconstruction($ability, $store, $reads);
        $this->app->instance(PlayerRatingReconstruction::class, $service);
        return $service;
    }

    private function snapshot(): array
    {
        $pools = [];
        foreach (array_keys(BallRatingModel::LABELS) as $i => $pool) {
            $pools[$pool] = ['ratings' => [42 => ['score' => 40.25 + $i, 'component' => 'group-'.$pool, 'confidence_label' => 'Low', 'comparable' => false,
                'name' => 'Must not be retained', 'email' => 'private@example.test']], 'components' => ['group-'.$pool => ['members' => [42], 'converged' => true]], 'policy' => ['ball_pool' => $pool]];
        }
        return ['reason' => null, 'ball_ratings' => $pools, 'source_events' => [1], 'source_matches' => ['match:1']];
    }

    public function test_exact_date_and_every_independent_pool_are_retained_without_private_identity_fields(): void
    {
        $payload = $this->fixture()->calculate('2026-11-01');
        $this->assertSame('2026-11-01', $payload['as_of']);
        $this->assertSame('retrospective_reconstruction', $payload['kind']);
        $this->assertSame(3, $payload['rating_count']);
        $this->assertSame(1, $payload['rated_player_count']);
        $this->assertSame(['red', 'orange', 'standard'], array_keys($payload['pools']));
        $this->assertSame(42.25, $payload['pools']['standard']['ratings'][42]['score']);
        $this->assertSame('source-fingerprint', $payload['source_fingerprint']);
        $this->assertSame(['fictional' => 'guard'], $payload['publication_guard']);
        $this->assertStringNotContainsString('private@example.test', json_encode($payload));
        $this->assertDirectoryDoesNotExist($this->temporaryStorage);
        Bus::assertNothingDispatched(); Mail::assertNothingSent();
    }

    public function test_save_is_private_atomic_idempotent_and_never_overwrites_a_different_reconstruction(): void
    {
        $service = $this->fixture();
        $payload = $service->calculate('2026-11-01');
        $saved = $service->save($payload);
        $path = $service->path('2026-11-01');
        $original = file_get_contents($path);
        $this->assertSame($saved, $service->save($saved));
        $this->assertSame($original, file_get_contents($path));
        $payload['built_at'] = '2026-12-07T12:00:00+02:00';
        $this->assertSame($saved, $service->save($payload));
        $this->assertSame($original, file_get_contents($path));
        $this->assertSame([], glob(dirname($path).'/.reconstruction-*'));
        $payload['source_fingerprint'] = 'changed-source';
        try { $service->save($payload); $this->fail('A historical reconstruction was replaced.'); }
        catch (\RuntimeException) { $this->assertSame($original, file_get_contents($path)); }
        $this->assertFileDoesNotExist(storage_path('app/private/player-rating-history.json'));
        Bus::assertNothingDispatched(); Mail::assertNothingSent();
    }

    public function test_invalid_dates_and_future_dates_are_rejected_before_any_calculation(): void
    {
        $service = $this->fixture();
        foreach (['2026-11-31', '2026-2-01', '../2026-11-01', '2026-12-07', '2026-11-01 12:00'] as $value) {
            try { $service->date($value); $this->fail('Accepted invalid date '.$value); }
            catch (\InvalidArgumentException) { $this->assertTrue(true); }
        }
    }

    public function test_withheld_and_nonconverged_models_cannot_produce_a_saved_reconstruction(): void
    {
        $snapshot = $this->snapshot(); $snapshot['ball_ratings']['standard']['components']['group-standard']['converged'] = false;
        $service = $this->fixture($snapshot);
        $this->expectException(\RuntimeException::class);
        $service->calculate('2026-11-01');
    }

    public function test_withheld_source_calculation_fails_without_creating_a_file(): void
    {
        $this->fixture(['reason' => 'Source cannot be published']);
        $this->artisan('player-ratings:reconstruct', ['date' => '2026-11-01', '--save' => true])->assertFailed();
        $this->assertFileDoesNotExist(storage_path('app/private/player-rating-reconstructions/2026-11-01.json'));
        Bus::assertNothingDispatched(); Mail::assertNothingSent();
    }

    public function test_missing_standard_rating_remains_absent_without_substituting_or_zero_filling(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['ball_ratings']['standard'] = ['ratings' => [], 'components' => [], 'unrated_reason' => 'No eligible evidence'];
        $payload = $this->fixture($snapshot)->calculate('2026-11-01');
        $this->assertSame([], $payload['pools']['standard']['ratings']);
        $this->assertSame('No eligible evidence', $payload['pools']['standard']['unrated_reason']);
        $this->assertSame(2, $payload['rating_count']);
        $this->assertSame(1, $payload['rated_player_count']);
    }

    public function test_check_command_does_not_write_and_save_command_records_explicit_reconstruction(): void
    {
        $this->fixture();
        $this->artisan('player-ratings:reconstruct', ['date' => '2026-11-01'])->assertSuccessful();
        $this->assertFileDoesNotExist(storage_path('app/private/player-rating-reconstructions/2026-11-01.json'));
        $this->artisan('player-ratings:reconstruct', ['date' => '2026-11-01', '--save' => true])->assertSuccessful();
        $saved = json_decode(file_get_contents(storage_path('app/private/player-rating-reconstructions/2026-11-01.json')), true);
        $this->assertSame('2026-11-01', $saved['as_of']);
        $this->assertSame('retrospective_reconstruction', $saved['kind']);
        Bus::assertNothingDispatched(); Mail::assertNothingSent();
    }

    public function test_december_cutoff_is_calculated_and_saved_independently_of_november(): void
    {
        $november = $this->fixture();
        $november->save($november->calculate('2026-11-01'));
        $novemberPath = $november->path('2026-11-01');
        $original = file_get_contents($novemberPath);
        $december = $this->fixture(cutoff: '2026-12-01');
        $saved = $december->save($december->calculate('2026-12-01'));
        $this->assertSame('2026-12-01', $saved['as_of']);
        $this->assertFileExists($december->path('2026-12-01'));
        $this->assertSame($original, file_get_contents($novemberPath));
        $this->assertNotSame(json_decode($original, true)['reconstruction_key'], $saved['reconstruction_key']);
    }
}
