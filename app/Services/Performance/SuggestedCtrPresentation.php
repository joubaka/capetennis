<?php

namespace App\Services\Performance;

/** Evidence wording only: never filters players or changes a saved score. */
class SuggestedCtrPresentation
{
    public const EXPLANATION = 'Suggested CTR: based on limited, older or indirect evidence. More recorded singles results are needed to support this estimate. All CTR ratings remain provisional.';

    public static function isSuggested(array $rating, bool $local = false): bool
    {
        if ($local || isset($rating['within_group_score']) || !empty($rating['local'])
            || ($rating['comparable'] ?? true) === false || ($rating['connection_status'] ?? null) === 'disconnected'
            || !empty($rating['historical_connection']) || ($rating['evidence_basis'] ?? null) === 'finish_only') {
            return true;
        }
        // Current estimates carry the index; historical projections may retain only its normalized label.
        $label = array_key_exists('confidence_index', $rating)
            ? AbilityConfidenceDisplay::normalize($rating)['confidence_label']
            : ($rating['confidence_label'] ?? $rating['confidence'] ?? 'Low');

        return !in_array($label, ['Medium', 'High'], true);
    }
}
