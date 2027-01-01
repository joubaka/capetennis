<?php

namespace App\Services\Marketing;

use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use Carbon\CarbonImmutable;
use GdImage;
use Normalizer;

class InstagramWrapGraphic
{
    private const SIZE = 1080;

    /** Group only for presentation. Existing published snapshots keep their original slide numbers. */
    public static function monthlySlides(InstagramMonthlyMoversPost $post): array
    {
        $sections = $post->content['ratings'];
        if (($post->content['monthly_layout'] ?? null) !== 'paired-v1') {
            return $sections;
        }

        $byLabel = array_column($sections, null, 'label');
        $slides = isset($byLabel['Green/Yellow CTR']) ? [$byLabel['Green/Yellow CTR']] : [];
        $orange = $byLabel['Orange Ball'] ?? null;
        $red = $byLabel['Red Ball'] ?? null;
        if ($orange && $red) {
            $slides[] = ['label' => 'Orange Ball and Red Ball', 'pools' => [$orange, $red]];
        } elseif ($orange || $red) {
            $slides[] = $orange ?? $red;
        }

        return $slides;
    }

    public static function monthlyGain(string $value): string
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return $value;
        }

        return (float) $value < 0.005 ? '<0.01' : '+'.number_format((float) $value, 2);
    }

    public function jpeg(InstagramWeeklyWrap $wrap, int $slide = 0): string
    {
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);
        $colours = [
            'white' => imagecolorallocate($image, 255, 255, 255),
            'navy' => imagecolorallocate($image, 15, 39, 77),
            'muted' => imagecolorallocate($image, 66, 86, 112),
            'blue' => imagecolorallocate($image, 234, 241, 249),
            'orange' => imagecolorallocate($image, 222, 109, 26),
        ];
        imagefill($image, 0, 0, $colours['white']);
        if ($wrap instanceof InstagramFridayEntriesPost) {
            $this->fridayCard($image, $wrap, $colours);
        } elseif ($slide === 0) {
            $this->cover($image, $wrap, $colours);
        } else {
            $monthly = $wrap instanceof InstagramMonthlyMoversPost;
            $section = ($monthly ? self::monthlySlides($wrap) : $wrap->content['ratings'])[$slide - 1];
            if ($monthly && isset($section['pools'])) {
                $this->pairedMovers($image, $section['pools'], $colours);
            } else {
                $this->ratingCard($image, $section, $colours, $wrap->content['review_layout'][$section['label']] ?? null, $monthly);
            }
        }

        ob_start();
        imagejpeg($image, null, 92);

        return ob_get_clean();
    }

    private function pairedMovers(GdImage $image, array $pools, array $colours): void
    {
        $this->logo($image, 42, 8, 148);
        $this->text($image, 'BIGGEST MOVERS OF THE MONTH', 190, 78, 29, $colours['navy'], true, 828);
        $period = $pools[0]['comparison_start'].' to '.$pools[0]['date'];
        if (isset($pools[0]['recalculated'], $pools[1]['recalculated'])) {
            $period = $pools[0]['recalculated'] === $pools[1]['recalculated']
                ? $pools[0]['recalculated'] : 'CTR gains  /  '.$period;
        }
        $this->text($image, $period, 190, 121, 22, $colours['muted'], width: 828);

        $groups = array_map(fn ($pool) => collect($pool['players'])->groupBy('gender'), $pools);
        $rowCount = array_sum(array_map(fn ($group) => max(1, $group->get('Boys')?->count() ?? 0)
            + max(1, $group->get('Girls')?->count() ?? 0), $groups));
        $height = min(82, intdiv(700, $rowCount));
        $size = min(26, (int) ($height * 0.49));
        $y = 149;
        foreach ($pools as $index => $pool) {
            $accent = $index === 0 ? imagecolorallocate($image, 155, 70, 15) : imagecolorallocate($image, 161, 42, 55);
            $tint = $index === 0 ? imagecolorallocate($image, 255, 244, 233) : imagecolorallocate($image, 254, 239, 241);
            imagefilledrectangle($image, 62, $y, 1018, $y + 5, $accent);
            $this->text($image, $pool['label'], 62, $y + 72, 40, $accent, true);
            $adjusted = ! empty($pool['reference_adjusted']);
            $this->text($image, $adjusted ? 'REFERENCE-ADJUSTED CTR GAIN' : 'CTR GAIN', $adjusted ? 575 : 849, $y + 69, 18, $colours['muted'], true, 440);
            $y += 94;
            $row = 0;
            foreach (['Boys', 'Girls'] as $gender) {
                foreach ($groups[$index]->get($gender, [null]) as $rank => $player) {
                    if ($row++ % 2 === 0) {
                        imagefilledrectangle($image, 62, $y, 1018, $y + $height - 3, $tint);
                    }
                    $base = $y + intdiv($height, 2) + (int) round($size * 0.39);
                    if ($rank === 0) {
                        $this->text($image, $gender, 82, $base, min(25, $size), $accent, true);
                    }
                    if ($player) {
                        $this->text($image, (string) ($rank + 1), 257, $base, min(24, $size), $accent, true);
                        $this->text($image, $player['name'], 325, $base, min(28, $size + 2), $colours['navy'], width: 500);
                        $this->text($image, self::monthlyGain($player['value']), 870, $base, $size, $accent, true, 140);
                    } else {
                        $this->text($image, 'No qualifying gains', 325, $base, min(23, $size), $colours['muted']);
                    }
                    $y += $height;
                }
            }
            $y += 25;
        }
    }

    private function fridayCard(GdImage $image, InstagramFridayEntriesPost $post, array $colours): void
    {
        $week = CarbonImmutable::parse($post->week_of, WeeklyInstagramWrap::TIMEZONE);
        $this->logo($image, 42, 8, 148);
        $this->text($image, 'CAPE TENNIS', 190, 98, 33, $colours['navy'], bold: true);
        imagefilledrectangle($image, 62, 149, 1018, 154, $colours['orange']);
        $this->text($image, 'Entries closing next week', 62, 231, 54, $colours['navy'], bold: true, width: 956);
        $this->text($image, $week->format('j M').' – '.$week->addDays(6)->format('j M Y').' · South African time', 62, 279, 25, $colours['muted'], width: 956);

        foreach ($post->content['entries'] as $index => $entry) {
            $top = 320 + $index * 108;
            imagefilledrectangle($image, 62, $top, 1018, $top + 96, $colours['blue']);
            $this->text($image, $entry['name'], 82, $top + 37, 32, $colours['navy'], bold: true, width: 916);
            $closes = CarbonImmutable::parse($entry['closes'])->setTimezone(WeeklyInstagramWrap::TIMEZONE);
            $this->text($image, 'Closes '.$closes->format('D j M · H:i'), 82, $top + 75, 26, $colours['muted']);
        }

        $footer = ! empty($post->content['more_entries']) ? 'See all open entries via the link in bio.' : 'Enter via the link in bio.';
        $this->text($image, $footer, 62, 1025, 27, $colours['navy'], bold: true, width: 956);
    }

    private function cover(GdImage $image, InstagramWeeklyWrap $wrap, array $colours): void
    {
        $this->logo($image, 340, 2, 400);
        imagefilledrectangle($image, 0, 392, 1079, 1079, $colours['navy']);
        imagefilledrectangle($image, 0, 392, 1079, 403, $colours['orange']);
        $this->text($image, 'Weekly Wrap', 76, 582, 94, $colours['white'], bold: true, width: 928);
        $week = CarbonImmutable::parse($wrap->week_of);
        $date = $week->subDays(7)->format('j M').' - '.$week->subDay()->format('j M Y');
        $this->text($image, $date, 76, 673, 42, $colours['white']);

        $labels = collect(['results' => 'Results', 'ratings' => 'Ratings', 'entries' => 'Open entries'])
            ->filter(fn (string $label, string $key) => $wrap->content[$key] !== [])->implode('  /  ');
        $this->text($image, $labels, 76, 749, 32, $colours['white']);
        if (isset($wrap->content['ratings'][0]['recalculated'])) {
            $this->text($image, $wrap->content['ratings'][0]['recalculated'], 76, 809, 27, $colours['white']);
        }

        imagefilledrectangle($image, 0, 860, 1079, 1079, $colours['orange']);
        imagesetthickness($image, 4);
        imagerectangle($image, 76, 899, 1004, 1115, $colours['white']);
        imageline($image, 540, 899, 540, 1079, $colours['white']);
        imageline($image, 76, 1020, 1004, 1020, $colours['white']);
    }

    private function ratingCard(GdImage $image, array $section, array $colours, ?array $reviewLayout, bool $monthly): void
    {
        $pool = strtolower($section['label']);
        $accent = match (true) {
            str_starts_with($pool, 'red') => imagecolorallocate($image, 161, 42, 55),
            str_starts_with($pool, 'orange') => imagecolorallocate($image, 155, 70, 15),
            default => imagecolorallocate($image, 27, 110, 80),
        };

        $this->logo($image, 42, 8, 148);
        $this->text($image, $monthly ? 'BIGGEST MOVERS OF THE MONTH' : 'WEEKLY WRAP', 190, 97, 29, $colours['navy'], bold: true, width: 828);
        imagefilledrectangle($image, 62, 149, 1018, 154, $accent);
        $this->text($image, str_replace(' · ', ' / ', $section['label']), 62, 229, 51, $colours['navy'], bold: true, width: 956);
        $measure = $monthly || str_starts_with($section['players'][0]['value'] ?? '', '+') ? 'CTR point gains' : 'Saved ratings';
        $dates = isset($section['comparison_start']) ? $section['comparison_start'].' to '.$section['date'] : $section['date'];
        $this->text($image, $section['recalculated'] ?? $measure.'  /  '.$dates, 62, 280, 23, $colours['muted'], width: 956);

        if ($reviewLayout !== null) {
            $this->reviewRatings($image, $reviewLayout, $colours, $accent);

            return;
        }

        $estimates = collect($section['estimates'] ?? [])->groupBy('gender');
        if ($monthly || isset($section['players'][0]['gender']) || $estimates->isNotEmpty()) {
            $groups = collect($section['players'])->groupBy('gender');
            foreach (['Boys' => 62, 'Girls' => 552] as $gender => $left) {
                $this->text($image, $gender, $left + 12, 348, 29, $accent, bold: true);
                if ($monthly && ! $groups->has($gender)) {
                    $this->text($image, 'No qualifying gains', $left + 12, 418, 24, $colours['muted']);
                }
                foreach ($groups->get($gender, []) as $index => $player) {
                    $top = 370 + 82 * $index;
                    $lowConfidence = ! empty($player['low_confidence']);
                    if ($index % 2 === 0) {
                        imagefilledrectangle($image, $left, $top, $left + 466, $top + 79, $colours['blue']);
                    }
                    $this->text($image, (string) ($index + 1), $left + 12, $top + 49, 24, $accent, bold: true);
                    $this->text($image, $player['name'], $left + 48, $top + ($lowConfidence ? 34 : 49), 27, $colours['navy'], width: 306);
                    if ($lowConfidence) {
                        $this->text($image, '(low confidence)', $left + 48, $top + 63, 21, $colours['muted'], width: 306);
                    }
                    $value = $monthly ? self::monthlyGain($player['value']) : $player['value'];
                    $this->text($image, $value, $left + 364, $top + 49, 24, $accent, bold: true, width: 90);
                }
            }

            if ($estimates->isNotEmpty()) {
                $rankedRows = max($groups->get('Boys', collect())->count(), $groups->get('Girls', collect())->count());
                $divider = 383 + 82 * max(1, $rankedRows);
                if ($rankedRows === 0) {
                    $this->text($image, 'No ranked ratings', 74, 418, 26, $colours['muted']);
                }
                imageline($image, 62, $divider, 1018, $divider, $colours['muted']);
                $this->text($image, 'Low-confidence estimates', 62, $divider + 45, 30, $colours['navy'], bold: true);
                $this->text($image, 'Selected / unranked', 695, $divider + 45, 22, $colours['muted'], width: 323);
                foreach (['Boys' => 62, 'Girls' => 552] as $gender => $left) {
                    if (! $estimates->has($gender)) {
                        continue;
                    }
                    $this->text($image, $gender, $left + 12, $divider + 80, 22, $accent, bold: true);
                    foreach ($estimates[$gender] as $index => $player) {
                        $baseline = $divider + 118 + 47 * $index;
                        $this->text($image, $player['name'], $left + 12, $baseline, 25, $colours['navy'], width: 339);
                        $this->text($image, $player['value'], $left + 364, $baseline, 24, $colours['muted'], width: 90);
                    }
                }
            }

            if ($estimates->isNotEmpty() || in_array(true, array_column($section['players'], 'low_confidence'), true)) {
                $this->text($image, WeeklyInstagramWrap::LOW_CONFIDENCE_EXPLANATION, 62, 1051, 21, $colours['muted'], width: 956);
            }

            return;
        }

        $rowHeight = min(90, intdiv(720, max(1, count($section['players']))));
        $baseline = intdiv($rowHeight, 2) + 11;
        foreach ($section['players'] as $index => $player) {
            $top = 311 + $rowHeight * $index;
            if ($index % 2 === 0) {
                imagefilledrectangle($image, 62, $top, 1018, $top + $rowHeight - 3, $colours['blue']);
            }
            $this->text($image, (string) ($index + 1), 83, $top + $baseline, 28, $accent, bold: true);
            $this->text($image, $player['name'], 145, $top + $baseline, 34, $colours['navy'], width: 660);
            $this->text($image, $player['value'], 838, $top + $baseline, 32, $accent, bold: true, width: 155);
        }
    }

    private function reviewRatings(GdImage $image, array $layout, array $colours, int $accent): void
    {
        $ranked = $this->reviewGroups($layout, false);
        $estimates = $this->reviewGroups($layout, true);
        $rankedRows = max(1, ...array_values(array_map('count', $ranked)));
        $estimateRows = max(array_map('count', $estimates));
        $rowHeight = min(60, intdiv($estimateRows > 0 ? 573 : 640, $rankedRows + $estimateRows));
        $this->reviewRows($image, $ranked, 350, $rowHeight, 'No ranked ratings', $colours, $accent);

        if ($estimateRows === 0) {
            return;
        }

        $divider = 363 + $rankedRows * $rowHeight;
        imageline($image, 62, $divider, 1018, $divider, $colours['muted']);
        $this->text($image, 'Low Confidence Estimates', 62, $divider + 44, 34, $colours['navy'], bold: true);
        $this->reviewRows($image, $estimates, $divider + 95, $rowHeight, 'No estimates', $colours, $accent);
        $this->text($image, WeeklyInstagramWrap::LOW_CONFIDENCE_EXPLANATION, 62, 1051, 21, $colours['muted'], width: 956);
    }

    private function reviewGroups(array $layout, bool $estimates): array
    {
        return collect($layout)->map(fn (array $group) => collect($group)
            ->filter(fn (array $row) => $row['low'] === $estimates)
            ->sortByDesc(fn (array $row) => (float) $row['score'])
            ->values()
            ->all())->all();
    }

    private function reviewRows(GdImage $image, array $groups, int $top, int $rowHeight, string $empty, array $colours, int $accent): void
    {
        foreach (['Boys' => 62, 'Girls' => 552] as $gender => $left) {
            $this->text($image, $gender, $left + 12, $top - 15, 26, $accent, bold: true);
            $rows = $groups[$gender];
            if ($rows === []) {
                $this->text($image, $empty, $left + 12, $top + 26, 22, $colours['muted']);
            }
            $fontSize = min(26, $rowHeight - 12);
            foreach ($rows as $index => $row) {
                $rowTop = $top + $rowHeight * $index;
                $baseline = $rowTop + intdiv($rowHeight + $fontSize, 2) - 1;
                if ($index % 2 === 0) {
                    imagefilledrectangle($image, $left, $rowTop, $left + 466, $rowTop + $rowHeight - 2, $colours['blue']);
                }
                $this->text($image, (string) ($index + 1), $left + 12, $baseline, min(22, $fontSize), $accent, bold: true);
                $this->text($image, $row['name'], $left + 48, $baseline, $fontSize, $colours['navy'], width: 306);
                $this->text($image, $row['score'], $left + 364, $baseline, min(24, $fontSize), $accent, bold: true, width: 90);
            }
        }
    }

    private function logo(GdImage $image, int $x, int $y, int $size): void
    {
        $logo = imagecreatefrompng(public_path('assets/img/pwa/cape-tennis-app-512.png'));
        imagecopyresampled($image, $logo, $x, $y, 0, 0, $size, $size, imagesx($logo), imagesy($logo));
    }

    private function text(GdImage $image, string $text, int $x, int $y, int $size, int $colour, bool $bold = false, ?int $width = null): void
    {
        if ($text === '') {
            return;
        }

        // Compose combining marks before GD measures and draws the text.
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);
        if ($composed !== false) {
            $text = $composed;
        }

        // KaTeX lacks accented letters and the less-than sign used for tiny gains.
        $font = mb_check_encoding($text, 'ASCII') && ! str_contains($text, '<')
            ? public_path('assets/vendor/libs/quill/fonts/KaTeX_SansSerif-'.($bold ? 'Bold' : 'Regular').'.ttf')
            : base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans'.($bold ? '-Bold' : '').'.ttf');
        if ($width !== null) {
            $bounds = imagettfbbox($size, 0, $font, $text);
            if ($bounds && $bounds[2] - $bounds[0] > $width) {
                $size = (int) floor($size * $width / ($bounds[2] - $bounds[0]));
            }
        }

        imagettftext($image, $size, 0, $x, $y, $colour, $font, $text);
    }
}
