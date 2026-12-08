<?php

namespace App\Support;

/** Presentation groups only; submitted workflow keys remain controller-owned. */
final class DrawSetupChoices
{
    public static function families(array $options): array
    {
        $families = [
            'round_robin' => ['label' => 'Round robin', 'description' => 'Play in groups, then finish with standings, playoffs or another group stage.', 'default' => 'round_robin_playoffs', 'basic' => ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'], 'advanced' => ['qualification_round_robin_playoffs', 'interpro_rr_feed_in']],
            'knockout' => ['label' => 'Knockout', 'description' => 'Winners advance. Eliminated players do not continue.', 'default' => 'playoffs', 'basic' => ['playoffs'], 'advanced' => []],
            'monrad' => ['label' => 'Monrad / placement', 'description' => 'Winners and losers continue to decide finishing positions.', 'default' => 'monrad', 'basic' => ['monrad', 'feed_in_monrad'], 'advanced' => ['custom_monrad']],
        ];
        $known = [];
        foreach ($families as $key => &$family) {
            foreach (['basic', 'advanced'] as $level) {
                $family[$level] = array_values(array_filter($family[$level], fn ($value) => array_key_exists($value, $options)));
                $known = array_merge($known, $family[$level]);
            }
            if (! in_array($family['default'], array_merge($family['basic'], $family['advanced']), true)) {
                $family['default'] = $family['basic'][0] ?? $family['advanced'][0] ?? null;
            }
        }
        unset($family);
        $remaining = array_values(array_diff(array_keys($options), $known));
        if ($remaining) {
            $families['other'] = ['label' => 'Other existing formats', 'description' => 'Additional supported setup options.', 'default' => $remaining[0], 'basic' => $remaining, 'advanced' => []];
        }
        return array_filter($families, fn ($family) => $family['basic'] || $family['advanced']);
    }
}
