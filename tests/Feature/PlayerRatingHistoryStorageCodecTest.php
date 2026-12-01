<?php

namespace Tests\Feature;

use App\Services\Performance\{AllAgeRatingModel, PlayerHistoryProjectionStore, PlayerRatingHistoryStorageCodec, PlayerRatingHistoryStore, PlayerRatingReadBudget};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PlayerRatingHistoryStorageCodecTest extends TestCase
{
    private string $path;
    private PlayerRatingHistoryStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = storage_path('framework/testing/history-codec-'.bin2hex(random_bytes(8)).'.json');
        $this->store = new class($this->path) extends PlayerRatingHistoryStore {
            public function __construct(private string $testPath) {}
            public function path(): string { return $this->testPath; }
            public function policyHash(): string { return str_repeat('c', 64); }
        };
        $this->mock(PlayerRatingReadBudget::class)->shouldReceive('ensure')->andReturn(true);
        $this->mock(PlayerHistoryProjectionStore::class)->shouldReceive('invalidate')->byDefault()->andReturnNull();
    }

    protected function tearDown(): void
    {
        File::delete($this->path);
        parent::tearDown();
    }

    private function saved(int $players = 0): array
    {
        $today = CarbonImmutable::today('Africa/Johannesburg');
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) {
            $date = $offset ? $today->startOfMonth()->subMonths($offset)->endOfMonth() : $today;
            $row = ['score' => 50.5, 'component' => 'synthetic-standard-component', 'group' => str_repeat('a', 64),
                'last_activity' => $date->toDateString(), 'confidence_label' => 'Medium', 'last_direct_match' => $date->toDateString(),
                'recent_played' => 3, 'direct_opponents' => 2, 'played_events' => 1, 'proxy_dated_matches' => 0,
                'evidence_basis' => 'matches', 'finish_events' => 0, 'inferred' => 0,
                'connection_status' => 'disconnected', 'historical_connection' => false, 'connection_age_days' => null, 'connection_reference_date' => null];
            $months[] = ['date' => $date->toDateString(), 'cohorts' => [AllAgeRatingModel::COHORT => $players ? array_fill_keys(range(1, $players), $row) : []]];
        }
        return ['version' => PlayerRatingHistoryStore::VERSION, 'policy_hash' => $this->store->policyHash(), 'source_fingerprint' => str_repeat('b', 64),
            'as_of' => $today->toDateString(), 'built_at' => $today->toIso8601String(), 'months' => $months, 'evidence' => [],
            'publication_manifest' => ['events' => []], 'future_metadata' => ['unchanged' => true]];
    }

    public function test_legitimate_repeated_rating_rows_fit_without_raising_cap_or_removing_any_data(): void
    {
        $saved = $this->saved(4000);
        $rawBytes = strlen(json_encode($saved, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->assertGreaterThan(PlayerRatingHistoryStore::MAX_BYTES, $rawBytes);
        $bytes = $this->store->checkReplacement($saved, $saved['source_fingerprint']);
        $this->assertLessThan(PlayerRatingHistoryStore::MAX_BYTES, $bytes);
        $this->assertLessThan($rawBytes * .75, $bytes, 'Repeated row-key compaction should provide substantial headroom.');
        $this->assertFileDoesNotExist($this->path);
        $this->store->replace($saved, $saved['source_fingerprint']);
        $this->assertSame($bytes, filesize($this->path));
        $this->assertSame($saved, $this->store->read());
        $this->assertSame(20 * 1024 * 1024, PlayerRatingHistoryStore::MAX_BYTES);
        if (getenv('CT_HISTORY_CODEC_REPORT') === '1') {
            fwrite(STDOUT, "\nSynthetic 48,000 rating rows: raw={$rawBytes}; stored={$bytes}; saved=".($rawBytes - $bytes)." bytes\n");
        }
    }

    public function test_existing_plain_json_remains_readable_and_new_tagged_json_expands_before_validation(): void
    {
        $saved = $this->saved(2);
        File::ensureDirectoryExists(dirname($this->path));
        File::put($this->path, json_encode($saved, JSON_THROW_ON_ERROR));
        $this->assertSame($saved, $this->store->read());
        $this->store->replace($saved, $saved['source_fingerprint']);
        $stored = json_decode(File::get($this->path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(PlayerRatingHistoryStorageCodec::ENCODING, $stored['storage_encoding']);
        $this->assertSame($saved, $this->store->read());
        $this->assertArrayNotHasKey('storage_encoding', $this->store->read());
    }

    public function test_encoded_oversize_failure_retains_last_good_file_and_does_not_invalidate_projections(): void
    {
        $saved = $this->saved(1);
        $this->store->replace($saved, $saved['source_fingerprint']);
        $before = File::get($this->path);
        $this->mock(PlayerHistoryProjectionStore::class)->shouldNotReceive('invalidate');
        $oversize = $saved + ['oversize_test_payload' => str_repeat('x', PlayerRatingHistoryStore::MAX_BYTES)];
        foreach (['checkReplacement', 'replace'] as $method) {
            try { $this->store->$method($oversize, $saved['source_fingerprint']); $this->fail('Oversize encoded history was accepted.'); }
            catch (\RuntimeException $error) { $this->assertSame('History exceeds storage limit.', $error->getMessage()); }
            $this->assertSame($before, File::get($this->path));
            $this->assertSame($saved, $this->store->read());
        }
    }

    public function test_unknown_or_malformed_encoding_and_invalid_restored_ratings_fail_closed(): void
    {
        $saved = $this->saved(1);
        $codec = new PlayerRatingHistoryStorageCodec;
        $stored = json_decode($codec->encode($saved), true, flags: JSON_THROW_ON_ERROR);
        $invalid = [];
        $unknown = $stored; $unknown['storage_encoding'] = 'unknown-v2'; $invalid[] = $unknown;
        $alias = $stored; $alias['months'][0]['cohorts'][AllAgeRatingModel::COHORT][1]['@unknown'] = 1; $invalid[] = $alias;
        $collision = $stored; $collision['months'][0]['cohorts'][AllAgeRatingModel::COHORT][1]['score'] = 99; $invalid[] = $collision;
        $badScore = $stored; $badScore['months'][0]['cohorts'][AllAgeRatingModel::COHORT][1]['@s'] = 101; $invalid[] = $badScore;
        File::ensureDirectoryExists(dirname($this->path));
        foreach ($invalid as $document) {
            File::put($this->path, json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $this->assertNull($this->store->read());
        }
    }
}
