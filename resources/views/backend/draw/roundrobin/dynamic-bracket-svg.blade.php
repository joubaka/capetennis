<svg class="ct-bracket-svg" width="{{ $svgData['totalWidth'] }}" height="{{ $svgData['totalHeight'] }}" viewBox="0 0 {{ $svgData['totalWidth'] }} {{ $svgData['totalHeight'] }}" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMinYMin meet" >
    @include('draw.partials.bracket-svg-style')
    <style>
        .player-name { font-family: 'Segoe UI', Arial, sans-serif; font-size: 12px; fill: #1e293b; font-weight: 600; }
        .score-green { font-family: monospace; font-size: 10px; fill: #059669; font-weight: 700; }
        .id-red { font-family: sans-serif; font-size: 9px; fill: #94a3b8; font-weight: 500; }
        .seed-origin { font-family: sans-serif; font-size: 8px; fill: #fff; font-weight: 700; }
        .seed-origin-bg { rx: 3; ry: 3; }
        .seed-origin-inline { font-family: sans-serif; font-size: 11px; fill: #6366f1; font-weight: 700; }
        .match-hit { fill: transparent; cursor: pointer; }
        .match-hit:hover { fill: rgba(99,102,241,0.07); }
        .match-score { font-family: monospace; font-size: 10px; fill: #059669; font-weight: 700; }
        .match-row-bg { fill: #ffffff; stroke: none; }
        @media print {
          .player-name { font-size: 15px !important; fill: #000 !important; font-weight: 700 !important; }
          .score-green { font-size: 13px !important; fill: #000 !important; }
          .id-red { display: none; }
          .seed-origin { font-size: 10px !important; fill: #000 !important; }
          .match-score { font-size: 12px !important; fill: #000 !important; }
          svg { background: #fff !important; }
        }
    </style>

    @php
        $seedMap  = $svgData['seedOriginMap'] ?? [];
        $byeSlots = $svgData['byeSlots'] ?? [];
        $isEmpty  = !empty($emptyBracket);

        $isAdmin = auth()->check() && method_exists(auth()->user(), 'hasRole') && (
            auth()->user()->hasRole('admin') || auth()->user()->hasRole('super-user')
        );

        // Build feeder map: for each fixture ID, which match_nr feeds winner/loser into it
        $winnerFeeders = [];
        $loserFeeders = [];
        foreach ($svgData['brackets'] as $_b) {
            foreach ($_b['rounds'] as $_matches) {
                foreach ($_matches as $_m) {
                    $_fx = $_m['fx'];
                    if ($_fx && $_fx->parent_fixture_id) {
                        $winnerFeeders[$_fx->parent_fixture_id][] = $_fx->match_nr;
                    }
                    if ($_fx && $_fx->loser_parent_fixture_id) {
                        $loserFeeders[$_fx->loser_parent_fixture_id][] = $_fx->match_nr;
                    }
                }
            }
            foreach ($_b['positionPlayoffs'] ?? [] as $_pp) {
                // Position playoff fixtures also feed into each other
                $_pfx = $_pp['fx'];
                if ($_pfx && $_pfx->parent_fixture_id) {
                    $winnerFeeders[$_pfx->parent_fixture_id][] = $_pfx->match_nr;
                }
                if ($_pfx && $_pfx->loser_parent_fixture_id) {
                    $loserFeeders[$_pfx->loser_parent_fixture_id][] = $_pfx->match_nr;
                }
            }
        }
    @endphp

    @foreach($svgData['brackets'] as $bracket)
        @php
            $bracketName = $bracket['name'] ?? 'Bracket';
            $bracketPositions = $bracket['positions'] ?? [];
            $bracketStartY = $bracket['startY'] ?? 100;
            $numRounds = $bracket['numRounds'] ?? 1;
            $posFrom = $bracket['posFrom'] ?? null;
            $posTo   = $bracket['posTo'] ?? null;

            $posLabel = ($posFrom && $posTo) ? "Pos {$posFrom}-{$posTo}" : '';
        @endphp

        {{-- Bracket Title --}}
        <text x="60" y="{{ $bracketStartY - 38 }}" style="font-family: 'Segoe UI', sans-serif; font-size: 15px; font-weight: 800; fill: #1e293b;">
            {{ $bracketName }}
        </text>
        @if($posLabel && $isAdmin)
            <text x="60" y="{{ $bracketStartY - 22 }}" style="font-family: sans-serif; font-size: 10px; font-weight: 500; fill: #64748b;">
                {{ $posLabel }}
            </text>
        @endif

        {{-- Round Labels --}}
        @foreach($bracket['rounds'] as $rn => $rMatches)
            @php
                $firstMatch = $rMatches[0] ?? null;
                $roundLabel = $firstMatch['roundLabel'] ?? "R$rn";
                $roundX = $firstMatch ? $firstMatch['x'] : (60 + ($rn - 1) * 200);
            @endphp
            <text x="{{ $roundX + (($firstMatch['width'] ?? 190) / 2) }}" y="{{ $bracketStartY - 28 }}" text-anchor="middle" style="font-family: sans-serif; font-size: 10px; font-weight: 600; fill: #64748b; letter-spacing: 0.5px;">
                {{ strtoupper($roundLabel) }}
            </text>
        @endforeach

        @foreach($bracket['rounds'] as $roundNum => $matches)
            @foreach($matches as $matchIndex => $match)
                @php
                    $fx = $match['fx'];
                    $x = $match['x'];
                    $y = $match['y'];
                    $w = $match['width'];
                    $h = $match['height'];  
                    
                    $topLineY = $y; 
                    $bottomLineY = $y + $h;
                    $midY = $y + ($h / 2);
                    $rightX = $x + $w;
                    
                    // LINKING LOGIC: Calculate which line to connect to in next round
                    $nextRoundX = $x + ($svgData['roundGap'] ?? 200); // ROUND_GAP constant
                    
                    // Determine if this is the top or bottom match of a pair
                    $isTopOfPair = ($matchIndex % 2 == 0);
                    
                    // Connect from midpoint to the appropriate line on next round match
                    $connectToY = $midY; // Default (for final round or debugging)
                    
                    $empty1 = is_null($fx?->registration1_id);
                    $empty2 = is_null($fx?->registration2_id);
                    $hasWinner = !is_null($fx?->winner_registration);
                    $isBye1 = $empty1 && !$fx?->registration1_source_group_id && ($roundNum === 1 || $hasWinner);
                    $isBye2 = $empty2 && !$fx?->registration2_source_group_id && ($roundNum === 1 || $hasWinner);
                    $p1 = $empty1 ? ($isBye1 ? 'BYE' : '---') : ($fx?->registration1?->players?->pluck('full_name')->join(' / ') ?? '---');
                    $p2 = $empty2 ? ($isBye2 ? 'BYE' : '---') : ($fx?->registration2?->players?->pluck('full_name')->join(' / ') ?? '---');
                    if ($empty1 && $fx?->registration1_source_group_id) $p1 = 'Awaiting #' . $fx->registration1_source_position;
                    if ($empty2 && $fx?->registration2_source_group_id) $p2 = 'Awaiting #' . $fx->registration2_source_position;

                    // Feeder labels: show "W1001" / "L1002" when slot is TBD
                    $wFeed = $fx ? ($winnerFeeders[$fx->id] ?? []) : [];
                    $lFeed = $fx ? ($loserFeeders[$fx->id] ?? []) : [];
                    sort($wFeed);
                    sort($lFeed);
                    $feed1 = '';
                    $feed2 = '';
                    if ($empty1 && !$isBye1 && !$isEmpty) {
                        if (count($wFeed) >= 2) $feed1 = 'W' . $wFeed[0];
                        elseif (count($wFeed) === 1) $feed1 = 'W' . $wFeed[0];
                        elseif (count($lFeed) >= 2) $feed1 = 'L' . $lFeed[0];
                        elseif (count($lFeed) === 1) $feed1 = 'L' . $lFeed[0];
                    }
                    if ($empty2 && !$isBye2 && !$isEmpty) {
                        if (count($wFeed) >= 2) $feed2 = 'W' . $wFeed[1];
                        elseif (count($wFeed) === 1 && count($lFeed) >= 1) $feed2 = 'L' . $lFeed[0];
                        elseif (count($lFeed) >= 2) $feed2 = 'L' . $lFeed[1];
                    }

                    if ($fx && in_array($fx->stage, ['PC2', 'PC4'], true) && !$isEmpty) {
                        if ($empty1) { $isBye1 = false; $feed1 = $match['feederLabel1'] ?? ''; $p1 = $feed1 ?: '---'; }
                        if ($empty2) { $isBye2 = false; $feed2 = $match['feederLabel2'] ?? ''; $p2 = $feed2 ?: '---'; }
                    }

                    $origin1 = $seedMap[$fx?->registration1_id] ?? null;
                    $origin2 = $seedMap[$fx?->registration2_id] ?? null;

                    // Seed source labels for round 1 (e.g. "A1", "C4")
                    $vSeedLabel1 = ($roundNum === 1) ? ($match['seedLabel1'] ?? null) : null;
                    $vSeedLabel2 = ($roundNum === 1) ? ($match['seedLabel2'] ?? null) : null;
                    if ($fx?->registration1_source_group_id) $vSeedLabel1 = ($draw->groups->firstWhere('id', $fx->registration1_source_group_id)?->name ?? 'Group') . $fx->registration1_source_position;
                    if ($fx?->registration2_source_group_id) $vSeedLabel2 = ($draw->groups->firstWhere('id', $fx->registration2_source_group_id)?->name ?? 'Group') . $fx->registration2_source_position;

                    if ($isEmpty) {
                        // Use virtual data from engine when fx is null
                        $vSL1 = $match['seedLabel1'] ?? null;
                        $vSL2 = $match['seedLabel2'] ?? null;
                        $vFL1 = $match['feederLabel1'] ?? null;
                        $vFL2 = $match['feederLabel2'] ?? null;

                        $p1 = ($roundNum === 1) ? ($origin1 ?? $vSL1 ?? '') : ($vFL1 ?? '');
                        $p2 = ($roundNum === 1) ? ($origin2 ?? $vSL2 ?? '') : ($vFL2 ?? '');
                        $feed1 = '';
                        $feed2 = '';
                        $origin1 = null;
                        $origin2 = null;
                    }
                    // Replace '---' with feeder label if available
                    if ($feed1 && ($p1 === '---' || $p1 === 'TBD')) $p1 = $feed1;
                    if ($feed2 && ($p2 === '---' || $p2 === 'TBD')) $p2 = $feed2;
                    if (($bracket['posTo'] ?? 0) - ($bracket['posFrom'] ?? 0) === 2 && $roundNum === 2 && $empty1 && $feed1) {
                        $p1 = 'Winner of preliminary';
                    }
                    $isFeeder1 = $empty1 && (str_starts_with($p1, 'W') || str_starts_with($p1, 'L'));
                    $isFeeder2 = $empty2 && (str_starts_with($p2, 'W') || str_starts_with($p2, 'L'));
                    $feederIsWin1 = str_starts_with($p1, 'W');
                    $feederIsWin2 = str_starts_with($p2, 'W');
                    $identity1 = !$empty1 && !$isFeeder1 && !$isEmpty;
                    $identity2 = !$empty2 && !$isFeeder2 && !$isEmpty;
                    $outcomes = \App\Support\ResultPresentation::classes($fx);
                    $winner1 = $identity1 && $outcomes[0] === 'winner-home';
                    $loser1 = $identity1 && $outcomes[0] === 'loser-home';
                    $winner2 = $identity2 && $outcomes[1] === 'winner-home';
                    $loser2 = $identity2 && $outcomes[1] === 'loser-home';
                    $identityWidth1 = min(150, max(42, min(mb_strlen($p1), 21) * 7 + 12));
                    $identityWidth2 = min(150, max(42, min(mb_strlen($p2), 21) * 7 + 12));
                @endphp

                <g>
                    {{-- Match box background --}}
                    <rect x="{{ $x }}" y="{{ $topLineY }}" width="{{ $w }}" height="{{ $h }}" class="match-row-bg" fill="#ffffff" />

                    {{-- Top Player --}}
                    @if($identity1)
                        <rect x="{{ $x + 1 }}" y="{{ $topLineY - 20 }}" width="{{ $identityWidth1 }}" height="17" rx="6" class="player-identity-bg{{ $winner1 ? ' winner' : ($loser1 ? ' loser' : '') }}" />
                    @endif
                    <text x="{{ $x + 5 }}" y="{{ $topLineY - 5 }}" class="player-name{{ $identity1 ? ' player-identity-text' : '' }}{{ $winner1 ? ' winner' : ($loser1 ? ' loser' : '') }}"
                        @if(!$isEmpty && !$isFeeder1 && $fx?->registration1_id) data-public-draw-registration="{{ $fx->registration1_id }}" @endif
                        @include('draw.partials.playoff-lucky-loser-attributes', ['fixture' => $fx, 'slot' => 1])
                        @if($isBye1 && !$isEmpty) style="fill: #94a3b8; font-style: italic;"
                        @endif>{{ $isEmpty || $isFeeder1 ? $p1 : Str::limit(preg_replace('/ \(LL\)$/', '', $p1), 18) }}@if(!$isEmpty && !$isFeeder1 && ($fx?->registration1?->competition_replacement['show_lucky_loser'] ?? false))<tspan fill="#b45309" font-size="10" font-weight="700"> LL</tspan>@endif</text>
                    <text x="{{ $x + 5 }}" y="{{ $topLineY + 12 }}" class="player-rating-line">@foreach($fx?->registration1?->players ?? [] as $ratedPlayer)<x-player-rating :player-id="$ratedPlayer->id" :context="$draw" :svg="true" />@endforeach</text>
                    @if($origin1 && $isAdmin)
                        @php $badgeX1 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX1 }}" y="{{ $topLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX1 + 9 }}" y="{{ $topLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $origin1 }}</text>
                    @elseif(!$isEmpty && $vSeedLabel1 && !$isBye1)
                        @php $badgeX1 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX1 }}" y="{{ $topLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX1 + 9 }}" y="{{ $topLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $vSeedLabel1 }}</text>
                    @endif
                    <line x1="{{ $x }}" y1="{{ $topLineY }}" x2="{{ $rightX }}" y2="{{ $topLineY }}" class="bracket-line" />

                    {{-- Bottom Player --}}
                    <line x1="{{ $x }}" y1="{{ $bottomLineY }}" x2="{{ $rightX }}" y2="{{ $bottomLineY }}" class="bracket-line" />
                    @if($identity2)
                        <rect x="{{ $x + 1 }}" y="{{ $bottomLineY - 20 }}" width="{{ $identityWidth2 }}" height="17" rx="6" class="player-identity-bg{{ $winner2 ? ' winner' : ($loser2 ? ' loser' : '') }}" />
                    @endif
                    <text x="{{ $x + 5 }}" y="{{ $bottomLineY - 5 }}" class="player-name{{ $identity2 ? ' player-identity-text' : '' }}{{ $winner2 ? ' winner' : ($loser2 ? ' loser' : '') }}"
                        @if(!$isEmpty && !$isFeeder2 && $fx?->registration2_id) data-public-draw-registration="{{ $fx->registration2_id }}" @endif
                        @include('draw.partials.playoff-lucky-loser-attributes', ['fixture' => $fx, 'slot' => 2])
                        @if($isBye2 && !$isEmpty) style="fill: #94a3b8; font-style: italic;"
                        @endif>{{ $isEmpty || $isFeeder2 ? $p2 : Str::limit(preg_replace('/ \(LL\)$/', '', $p2), 18) }}@if(!$isEmpty && !$isFeeder2 && ($fx?->registration2?->competition_replacement['show_lucky_loser'] ?? false))<tspan fill="#b45309" font-size="10" font-weight="700"> LL</tspan>@endif</text>
                    <text x="{{ $x + 5 }}" y="{{ $bottomLineY + 12 }}" class="player-rating-line">@foreach($fx?->registration2?->players ?? [] as $ratedPlayer)<x-player-rating :player-id="$ratedPlayer->id" :context="$draw" :svg="true" />@endforeach</text>
                    @if($origin2 && $isAdmin)
                        @php $badgeX2 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX2 }}" y="{{ $bottomLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX2 + 9 }}" y="{{ $bottomLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $origin2 }}</text>
                    @elseif(!$isEmpty && $vSeedLabel2 && !$isBye2)
                        @php $badgeX2 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX2 }}" y="{{ $bottomLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX2 + 9 }}" y="{{ $bottomLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $vSeedLabel2 }}</text>
                    @endif

                    {{-- Vertical Connector --}}
                    <line x1="{{ $rightX }}" y1="{{ $topLineY }}" x2="{{ $rightX }}" y2="{{ $bottomLineY }}" class="bracket-line" />

                    {{-- Horizontal Exit Line (Links to next round) - Skip for final round --}}
                    @if($roundNum < count($bracket['rounds']))
                        <line x1="{{ $rightX }}" y1="{{ $midY }}" x2="{{ $nextRoundX }}" y2="{{ $midY }}" class="bracket-line" />
                    @endif

                    {{-- Winner Line for Final Round --}}
                    @if($roundNum == count($bracket['rounds']))
                        @php
                            $winnerLineEndX = $rightX + 120;
                            $winnerId = $fx?->winner_registration;
                            $winnerName = '';
                            if ($winnerId) {
                                $winnerName = ($winnerId == $fx->registration1_id) ? $p1 : $p2;
                            }
                        @endphp
                        {{-- Horizontal winner line --}}
                        <line x1="{{ $rightX }}" y1="{{ $midY }}" x2="{{ $winnerLineEndX }}" y2="{{ $midY }}" class="bracket-line" />
                        
                        {{-- Winner name --}}
                        @if($winnerName && !$isEmpty)
                            <text x="{{ $winnerLineEndX + 10 }}" y="{{ $midY + 5 }}" class="player-name" style="fill: #176448; font-weight: 700;">
                                🏆 {{ Str::limit($winnerName, 30) }}
                            </text>
                        @endif
                    @endif

                    {{-- Score display --}}
                    @php
                        $scoreStr = $fx?->fixtureResults?->sortBy('set_nr')->map(fn($r) => $r->registration1_score . '-' . $r->registration2_score)->implode('  ');
                        $challengeSkipped = $fx && \App\Services\Draw\PositionChallengeService::skipped($fx);
                        $challengeBlocked = $fx && \App\Services\Draw\PositionChallengeService::blocked($fx);
                        $canEnterScore = !$empty1 && !$empty2 && !$hasWinner && !$challengeSkipped && !$challengeBlocked;
                        $automaticBye = $hasWinner && $empty1 !== $empty2 && !$scoreStr;
                    @endphp
                    @if($scoreStr && !$isEmpty)
                        <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" class="match-score" text-anchor="middle">{{ $scoreStr }}</text>
                    @elseif($challengeSkipped && !$isEmpty)
                        <text x="{{ $x + 5 }}" y="{{ $midY + 4 }}" class="automatic-note">Not played · earlier playoff stands</text>
                    @elseif($challengeBlocked && !$isEmpty)
                        <text x="{{ $x + 5 }}" y="{{ $midY + 4 }}" class="automatic-note">Withdrawn player · review required</text>
                    @elseif($automaticBye && !$isEmpty)
                        <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" class="automatic-note" text-anchor="middle">BYE · ADVANCES</text>
                    @endif

                    @if(!$isEmpty)
                        @if($isAdmin)
                            {{-- Middle Match Info (admin only) --}}
                            <text x="{{ $rightX - 6 }}" y="{{ $midY + 4 }}" class="id-red" text-anchor="end">#{{ $fx?->id }}</text>

                        @endif

                        {{-- Clickable hit area for score entry --}}
                        @if($canEnterScore && $isAdmin)
                            <rect x="{{ $x }}" y="{{ (auth()->user()?->can('replacePlayoffLuckyLoser', $draw) ?? false) ? $topLineY + 1 : $topLineY - 18 }}" width="{{ $w }}" height="{{ (auth()->user()?->can('replacePlayoffLuckyLoser', $draw) ?? false) ? max(1, $h - 2) : $h + 36 }}"
                                  class="match-hit bracket-score-btn"
                                  data-fixture-id="{{ $fx->id }}"
                                  data-home="{{ Str::limit($p1, 30) }}"
                                  data-away="{{ Str::limit($p2, 30) }}" />
                        @endif
                    @else
                        {{-- Virtual match number on empty bracket --}}
                        @php $vNr = $match['virtualMatchNr'] ?? null; @endphp
                        @if($vNr)
                            <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" text-anchor="middle" style="font-family: 'Segoe UI', sans-serif; font-size: 10px; fill: #94a3b8; font-weight: 600;">M{{ $vNr }}</text>
                        @endif
                    @endif
                </g>
            @endforeach
        @endforeach

        {{-- ===================================
             POSITION PLAYOFFS SECTION
             =================================== --}}
        @if(!empty($bracket['positionPlayoffs']))
            {{-- Section Title --}}
            <text x="60" y="{{ $bracket['positionPlayoffs'][0]['y'] - 30 }}" style="font-family: 'Segoe UI', sans-serif; font-size: 11px; font-weight: 700; fill: #64748b; letter-spacing: 0.5px;">POSITION PLAYOFFS</text>
            
            @foreach($bracket['positionPlayoffs'] as $playoff)
                @php
                    $fx = $playoff['fx'];
                    $x = $playoff['x'];
                    $y = $playoff['y'];
                    $w = $playoff['width'];
                    $h = $playoff['height'];
                    
                    $topLineY = $y;
                    $bottomLineY = $y + $h;
                    $midY = $y + ($h / 2);
                    $rightX = $x + $w;
                    
                    $empty1 = is_null($fx?->registration1_id);
                    $empty2 = is_null($fx?->registration2_id);
                    $hasWinner = !is_null($fx?->winner_registration);
                    $fxByeSlots = $byeSlots[$fx?->id] ?? [];
                    $isBye1 = $empty1 && !$fx?->registration1_source_group_id && ($hasWinner || !empty($fxByeSlots['slot1']));
                    $isBye2 = $empty2 && !$fx?->registration2_source_group_id && ($hasWinner || !empty($fxByeSlots['slot2']));
                    $p1 = $empty1 ? ($isBye1 ? 'BYE' : '---') : ($fx?->registration1?->players?->pluck('full_name')->join(' / ') ?? '---');
                    $p2 = $empty2 ? ($isBye2 ? 'BYE' : '---') : ($fx?->registration2?->players?->pluck('full_name')->join(' / ') ?? '---');
                    if ($empty1 && $fx?->registration1_source_group_id) $p1 = 'Awaiting #' . $fx->registration1_source_position;
                    if ($empty2 && $fx?->registration2_source_group_id) $p2 = 'Awaiting #' . $fx->registration2_source_position;
                    $label = $playoff['label'] ?? '';
                    $isFinal = $playoff['isFinal'] ?? false;

                    // Feeder labels for position playoffs
                    $wFeed = $fx ? ($winnerFeeders[$fx->id] ?? []) : [];
                    $lFeed = $fx ? ($loserFeeders[$fx->id] ?? []) : [];
                    sort($wFeed);
                    sort($lFeed);
                    $feed1 = '';
                    $feed2 = '';
                    if ($empty1 && !$isBye1 && !$isEmpty) {
                        if (count($wFeed) >= 2) $feed1 = 'W' . $wFeed[0];
                        elseif (count($wFeed) === 1 && count($lFeed) >= 1) $feed1 = 'W' . $wFeed[0];
                        elseif (count($lFeed) >= 2) $feed1 = 'L' . $lFeed[0];
                        elseif (count($lFeed) === 1) $feed1 = 'L' . $lFeed[0];
                    }
                    if ($empty2 && !$isBye2 && !$isEmpty) {
                        if (count($wFeed) >= 2) $feed2 = 'W' . $wFeed[1];
                        elseif (count($wFeed) === 1 && count($lFeed) >= 1) $feed2 = 'L' . $lFeed[0];
                        elseif (count($lFeed) >= 2) $feed2 = 'L' . $lFeed[1];
                    }

                    $origin1 = $seedMap[$fx?->registration1_id] ?? null;
                    $origin2 = $seedMap[$fx?->registration2_id] ?? null;

                    // Seed source labels for position playoffs (always single-match, treat as round 1)
                    $vSeedLabel1 = $origin1 ?? null;
                    $vSeedLabel2 = $origin2 ?? null;

                    if ($isEmpty) {
                        // Use virtual feeder labels from engine
                        $vFL1 = $playoff['feederLabel1'] ?? null;
                        $vFL2 = $playoff['feederLabel2'] ?? null;
                        $p1 = $origin1 ?? $vFL1 ?? '';
                        $p2 = $origin2 ?? $vFL2 ?? '';
                        $feed1 = '';
                        $feed2 = '';
                        $origin1 = null;
                        $origin2 = null;
                    }
                    if ($feed1 && ($p1 === '---' || $p1 === 'TBD')) $p1 = $feed1;
                    if ($feed2 && ($p2 === '---' || $p2 === 'TBD')) $p2 = $feed2;
                    $isFeeder1 = $empty1 && (str_starts_with($p1, 'W') || str_starts_with($p1, 'L'));
                    $isFeeder2 = $empty2 && (str_starts_with($p2, 'W') || str_starts_with($p2, 'L'));
                    $feederIsWin1 = str_starts_with($p1, 'W');
                    $feederIsWin2 = str_starts_with($p2, 'W');
                    $identity1 = !$empty1 && !$isFeeder1 && !$isEmpty;
                    $identity2 = !$empty2 && !$isFeeder2 && !$isEmpty;
                    $outcomes = \App\Support\ResultPresentation::classes($fx);
                    $winner1 = $identity1 && $outcomes[0] === 'winner-home';
                    $loser1 = $identity1 && $outcomes[0] === 'loser-home';
                    $winner2 = $identity2 && $outcomes[1] === 'winner-home';
                    $loser2 = $identity2 && $outcomes[1] === 'loser-home';
                    $identityWidth1 = min(150, max(42, min(mb_strlen($p1), 21) * 7 + 12));
                    $identityWidth2 = min(150, max(42, min(mb_strlen($p2), 21) * 7 + 12));
                @endphp

                <g>
                    {{-- Match box background --}}
                    <rect x="{{ $x }}" y="{{ $topLineY }}" width="{{ $w }}" height="{{ $h }}" class="match-row-bg" fill="#ffffff" />

                    {{-- Playoff Label --}}
                    <text x="{{ $x + ($w / 2) }}" y="{{ $y - ($isEmpty && !$fx ? 28 : 14) }}" text-anchor="middle" style="font-family: 'Segoe UI', sans-serif; font-size: 10px; fill: #64748b; font-weight: 600; letter-spacing: 0.5px;">
                        {{ strtoupper($label) }}
                    </text>

                    {{-- Top Player --}}
                    @if($identity1)
                        <rect x="{{ $x + 1 }}" y="{{ $topLineY - 20 }}" width="{{ $identityWidth1 }}" height="17" rx="6" class="player-identity-bg{{ $winner1 ? ' winner' : ($loser1 ? ' loser' : '') }}" />
                    @endif
                    <text x="{{ $x + 5 }}" y="{{ $topLineY - 5 }}" class="player-name{{ $identity1 ? ' player-identity-text' : '' }}{{ $winner1 ? ' winner' : ($loser1 ? ' loser' : '') }}"
                        @include('draw.partials.playoff-lucky-loser-attributes', ['fixture' => $fx, 'slot' => 1])
                        @if($isBye1 && !$isEmpty) style="fill: #94a3b8; font-style: italic;"
                        @endif>{{ $isEmpty || $isFeeder1 ? $p1 : Str::limit(preg_replace('/ \(LL\)$/', '', $p1), 18) }}@if(!$isEmpty && !$isFeeder1 && ($fx?->registration1?->competition_replacement['show_lucky_loser'] ?? false))<tspan fill="#b45309" font-size="10" font-weight="700"> LL</tspan>@endif</text>
                    <text x="{{ $x + 5 }}" y="{{ $topLineY + 12 }}" class="player-rating-line">@foreach($fx?->registration1?->players ?? [] as $ratedPlayer)<x-player-rating :player-id="$ratedPlayer->id" :context="$draw" :svg="true" />@endforeach</text>
                    @if($origin1 && $isAdmin)
                        @php $badgeX1 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX1 }}" y="{{ $topLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX1 + 9 }}" y="{{ $topLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $origin1 }}</text>
                    @elseif(!$isEmpty && $vSeedLabel1 && !$isBye1)
                        @php $badgeX1 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX1 }}" y="{{ $topLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX1 + 9 }}" y="{{ $topLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $vSeedLabel1 }}</text>
                    @endif
                    <line x1="{{ $x }}" y1="{{ $topLineY }}" x2="{{ $rightX }}" y2="{{ $topLineY }}" class="bracket-line" />

                    {{-- Bottom Player --}}
                    <line x1="{{ $x }}" y1="{{ $bottomLineY }}" x2="{{ $rightX }}" y2="{{ $bottomLineY }}" class="bracket-line" />
                    @if($identity2)
                        <rect x="{{ $x + 1 }}" y="{{ $bottomLineY - 20 }}" width="{{ $identityWidth2 }}" height="17" rx="6" class="player-identity-bg{{ $winner2 ? ' winner' : ($loser2 ? ' loser' : '') }}" />
                    @endif
                    <text x="{{ $x + 5 }}" y="{{ $bottomLineY - 5 }}" class="player-name{{ $identity2 ? ' player-identity-text' : '' }}{{ $winner2 ? ' winner' : ($loser2 ? ' loser' : '') }}"
                        @include('draw.partials.playoff-lucky-loser-attributes', ['fixture' => $fx, 'slot' => 2])
                        @if($isBye2 && !$isEmpty) style="fill: #94a3b8; font-style: italic;"
                        @endif>{{ $isEmpty || $isFeeder2 ? $p2 : Str::limit(preg_replace('/ \(LL\)$/', '', $p2), 18) }}@if(!$isEmpty && !$isFeeder2 && ($fx?->registration2?->competition_replacement['show_lucky_loser'] ?? false))<tspan fill="#b45309" font-size="10" font-weight="700"> LL</tspan>@endif</text>
                    <text x="{{ $x + 5 }}" y="{{ $bottomLineY + 12 }}" class="player-rating-line">@foreach($fx?->registration2?->players ?? [] as $ratedPlayer)<x-player-rating :player-id="$ratedPlayer->id" :context="$draw" :svg="true" />@endforeach</text>
                    @if($origin2 && $isAdmin)
                        @php $badgeX2 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX2 }}" y="{{ $bottomLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX2 + 9 }}" y="{{ $bottomLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $origin2 }}</text>
                    @elseif(!$isEmpty && $vSeedLabel2 && !$isBye2)
                        @php $badgeX2 = $rightX - 25; @endphp
                        <rect x="{{ $badgeX2 }}" y="{{ $bottomLineY - 14 }}" width="18" height="11" fill="#6366f1" rx="2" />
                        <text x="{{ $badgeX2 + 9 }}" y="{{ $bottomLineY - 5 }}" class="seed-origin" text-anchor="middle">{{ $vSeedLabel2 }}</text>
                    @endif

                    {{-- Vertical Connector --}}
                    <line x1="{{ $rightX }}" y1="{{ $topLineY }}" x2="{{ $rightX }}" y2="{{ $bottomLineY }}" class="bracket-line" />

                    {{-- Winner Line for Final Playoffs --}}
                    @if($isFinal)
                        @php
                            $winnerLineEndX = $rightX + 100;
                            $winnerId = $fx?->winner_registration;
                            $winnerName = '';
                            if ($winnerId) {
                                $winnerName = ($winnerId == $fx->registration1_id) ? $p1 : $p2;
                            }
                        @endphp
                        <line x1="{{ $rightX }}" y1="{{ $midY }}" x2="{{ $winnerLineEndX }}" y2="{{ $midY }}" class="bracket-line" />
                        @if($winnerName && !$isEmpty)
                            <text x="{{ $winnerLineEndX + 10 }}" y="{{ $midY + 5 }}" class="player-name" style="fill: #059669;">
                                {{ Str::limit($winnerName, 25) }}
                            </text>
                        @endif
                    @else
                        {{-- Connecting line to next playoff round --}}
                        <line x1="{{ $rightX }}" y1="{{ $midY }}" x2="{{ $x + 200 }}" y2="{{ $midY }}" class="bracket-line" />
                    @endif

                    {{-- Score display --}}
                    @php
                        $scoreStr = $fx?->fixtureResults?->sortBy('set_nr')->map(fn($r) => $r->registration1_score . '-' . $r->registration2_score)->implode('  ');
                        $canEnterScore = !$empty1 && !$empty2 && !$hasWinner;
                        $automaticBye = $hasWinner && $empty1 !== $empty2 && !$scoreStr;
                    @endphp
                    @if($scoreStr && !$isEmpty)
                        <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" class="match-score" text-anchor="middle">{{ $scoreStr }}</text>
                    @elseif($automaticBye && !$isEmpty)
                        <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" class="automatic-note" text-anchor="middle">BYE · ADVANCES</text>
                    @endif

                    @if(!$isEmpty)
                        @if($isAdmin)
                            {{-- Match Info (admin only) --}}
                            <text x="{{ $rightX - 6 }}" y="{{ $midY + 4 }}" class="id-red" text-anchor="end">#{{ $fx?->id }}</text>
                        @endif

                        {{-- Clickable hit area for score entry --}}
                        @if($canEnterScore && $isAdmin)
                            <rect x="{{ $x }}" y="{{ (auth()->user()?->can('replacePlayoffLuckyLoser', $draw) ?? false) ? $topLineY + 1 : $topLineY - 18 }}" width="{{ $w }}" height="{{ (auth()->user()?->can('replacePlayoffLuckyLoser', $draw) ?? false) ? max(1, $h - 2) : $h + 36 }}"
                                  class="match-hit bracket-score-btn"
                                  data-fixture-id="{{ $fx->id }}"
                                  data-home="{{ Str::limit($p1, 30) }}"
                                  data-away="{{ Str::limit($p2, 30) }}" />
                        @endif
                    @else
                        {{-- Virtual match number on empty bracket --}}
                        @php $vNr = $playoff['virtualMatchNr'] ?? null; @endphp
                        @if($vNr)
                            <text x="{{ $x + ($w / 2) }}" y="{{ $midY + 4 }}" text-anchor="middle" style="font-family: 'Segoe UI', sans-serif; font-size: 10px; fill: #94a3b8; font-weight: 600;">M{{ $vNr }}</text>
                        @endif
                    @endif
                </g>
            @endforeach
        @endif
    @endforeach
</svg>
@include('draw.partials.final-positions', ['draw' => $draw])
