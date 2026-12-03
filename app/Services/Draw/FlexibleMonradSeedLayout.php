<?php

namespace App\Services\Draw;

/** Read-only recognition of the editor's recorded automatic starting layout. */
final class FlexibleMonradSeedLayout
{
    public static function applies(array $draft): bool
    {
        if (($draft['seed_layout'] ?? false) === true) return true;
        $size = (int) ($draft['size'] ?? 0);
        if (!in_array($size, [4, 8, 16, 32, 64], true) || empty($draft['seeds']) || empty($draft['placement_sources'])) return false;
        $seeds = [1, 2];
        while (count($seeds) < $size) {
            $next = [];
            foreach ($seeds as $seed) array_push($next, $seed, count($seeds) * 2 + 1 - $seed);
            $seeds = $next;
        }
        $placed = 0;
        foreach ((array) ($draft['slots'] ?? []) as $path => $slot) {
            if (($slot['type'] ?? null) !== 'player') continue;
            $id = $slot['id'] ?? null;
            $seed = $draft['seeds'][$id] ?? null;
            $source = $draft['placement_sources'][$id] ?? [];
            if (!preg_match('/^[ab]{'.(int) log($size, 2).'}$/', $path)
                || !in_array($source['basis'] ?? null, ['nomination', 'registration', 'ctr', 'ctr_unavailable'], true)
                || ($source['path'] ?? null) !== $path || ($source['seed'] ?? null) !== $seed
                || $seed !== $seeds[bindec(strtr($path, ['a' => '0', 'b' => '1']))]) return false;
            $placed++;
        }
        return $placed > 0;
    }
}
