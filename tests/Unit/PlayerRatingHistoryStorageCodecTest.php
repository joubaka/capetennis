<?php

namespace Tests\Unit;

use App\Services\Performance\PlayerRatingHistoryStorageCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlayerRatingHistoryStorageCodecTest extends TestCase
{
    private function document(): array
    {
        $row = ['score' => 50.0, 'component' => 'component:separate', 'group' => str_repeat('a', 64),
            'last_activity' => '2026-11-30', 'confidence_label' => 'Medium', 'last_direct_match' => null,
            'recent_played' => 3, 'direct_opponents' => 2, 'played_events' => 1, 'proxy_dated_matches' => 0,
            'evidence_basis' => 'matches', 'finish_events' => 0, 'inferred' => 0,
            'connection_status' => 'recent', 'historical_connection' => false, 'connection_age_days' => 1,
            'connection_reference_date' => '2026-11-30', 'future_metadata' => ['number' => 1.0, 'empty' => [], 'truth' => true, 'unicode' => 'Ténnis 🎾', 'nested' => ['score' => 100]],
            '@s' => 'unknown literal key, not score', '@@s' => ['score' => 'nested untouched'], '@' => null, '@future' => true, '' => '', 7 => 'integer key', '01' => 'string numeric key'];
        return ['version' => 4, 'months' => [['date' => '2026-12-01', 'cohorts' => [
            'red ball · singles' => [37 => array_replace($row, ['score' => 12.25, 'component' => 'red-only'])],
            'orange ball · singles' => [37 => array_replace($row, ['score' => 48.5, 'component' => 'orange-only'])],
            'green/yellow ball · singles' => [37 => array_replace($row, ['score' => 67.0, 'component' => 'standard-only'])],
            'all ages · singles' => [37 => $row], 'empty pool' => [],
        ], 'ball_status' => ['red' => ['excluded' => 1, 'reason' => null]]]],
            'evidence' => [['score' => '6-3', 'players' => [37, 41], 'ball_type' => 'red', 'rating_ball_type' => 'red', '@s' => 'evidence untouched']],
            'publication_manifest' => ['events' => [7, 9], 'metadata' => ['component' => 'untouched']],
            'unknown_top_level' => ['nested' => ['score' => 0.0], 'empty' => null], 'source_fingerprint' => str_repeat('b', 64)];
    }

    public function test_exact_roundtrip_preserves_types_values_order_separate_pools_evidence_and_unknown_metadata(): void
    {
        $codec = new PlayerRatingHistoryStorageCodec;
        $saved = $this->document();
        $json = $codec->encode($saved);
        $this->assertSame($saved, $codec->decode($json));
        $this->assertSame($saved, $this->document(), 'Encoding must not mutate its input.');
        $stored = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(PlayerRatingHistoryStorageCodec::ENCODING, $stored['storage_encoding']);
        $this->assertSame($saved['evidence'], $stored['evidence']);
        $this->assertSame($saved['publication_manifest'], $stored['publication_manifest']);
        $row = $stored['months'][0]['cohorts']['all ages · singles'][37];
        $this->assertSame(50.0, $row['@s']);
        $this->assertSame('unknown literal key, not score', $row['@@s']);
        $this->assertSame(['score' => 'nested untouched'], $row['@@@s']);
        $this->assertArrayNotHasKey('score', $row);
    }

    public function test_old_plain_json_is_read_without_interpreting_alias_like_unknown_keys(): void
    {
        $saved = $this->document();
        $this->assertSame($saved, (new PlayerRatingHistoryStorageCodec)->decode(json_encode($saved, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
    }

    #[DataProvider('malformedDocuments')]
    public function test_tagged_malformed_or_ambiguous_documents_are_rejected(string $json): void
    {
        $this->expectException(\RuntimeException::class);
        (new PlayerRatingHistoryStorageCodec)->decode($json);
    }

    public static function malformedDocuments(): array
    {
        $tag = PlayerRatingHistoryStorageCodec::ENCODING;
        $document = fn ($row) => json_encode(['months' => [['cohorts' => ['ctr' => [37 => $row]]]], 'storage_encoding' => $tag], JSON_THROW_ON_ERROR);
        return [
            'unknown encoding' => ['{"months":[],"storage_encoding":"unknown-v2"}'],
            'null encoding' => ['{"months":[],"storage_encoding":null}'],
            'unknown alias' => [$document(['@unknown' => 1])],
            'long mapped key' => [$document(['score' => 1])],
            'decoded collision' => [$document(['@s' => 1, 'score' => 2])],
            'duplicate JSON key' => ['{"months":[{"cohorts":{"ctr":{"37":{"@s":1,"@s":2}}}}],"storage_encoding":"'.$tag.'"}'],
            'missing months' => ['{"storage_encoding":"'.$tag.'"}'],
            'scalar rating' => [$document('not a row')],
            'too many months' => [json_encode(['months' => array_fill(0, 13, ['cohorts' => []]), 'storage_encoding' => $tag], JSON_THROW_ON_ERROR)],
        ];
    }

    public function test_reserved_top_level_marker_cannot_be_overwritten_by_encoding(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PlayerRatingHistoryStorageCodec)->encode($this->document() + ['storage_encoding' => 'future metadata']);
    }
}
