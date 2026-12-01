<?php

namespace App\Services\Draw;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Private editorial placement labels, never authorization or rating evidence. */
class FlexibleMonradPlacementSources
{
    public function normalize(array $sources, array $slots, array $seeds, array $saved, bool $canUseCtr): array
    {
        Validator::make(['sources' => $sources], [
            'sources' => 'array|max:64', 'sources.*' => 'array:basis,path,seed',
            'sources.*.basis' => 'required|in:nomination,ctr,ctr_unavailable,registration,manual',
            'sources.*.path' => 'required|string|regex:/^[ab]{1,6}$/',
            'sources.*.seed' => 'nullable|integer|min:1|max:64',
        ])->validate();
        $paths = [];
        foreach ($slots as $path => $slot) if ($slot['type'] === 'player') $paths[(int) $slot['id']] = $path;
        $normalized = [];
        foreach ($sources as $id => $source) {
            if (!ctype_digit((string) $id) || !isset($paths[(int) $id])) {
                throw ValidationException::withMessages(['draft' => 'Placement labels must belong to assigned players in this draw.']);
            }
            $seed = $seeds[(int) $id] ?? null;
            $basis = $source['basis'];
            if ($source['path'] !== $paths[(int) $id] || ($source['seed'] ?? null) !== $seed) $basis = 'manual';
            if (!$canUseCtr && in_array($basis, ['ctr', 'ctr_unavailable'], true) && ($saved[$id] ?? null) !== $source) {
                throw ValidationException::withMessages(['draft' => 'Only Super Users can assign CTR placement labels.']);
            }
            $normalized[(int) $id] = ['basis' => $basis, 'path' => $paths[(int) $id], 'seed' => $seed];
        }
        return $normalized;
    }
}
