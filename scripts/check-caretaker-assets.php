<?php

declare(strict_types=1);

// Read-only public checks. Never print response bytes, headers or transport errors.
function caretakerAssetVerdict(int $status, string $body, bool $complete, bool $missing, string $type, string $path): string
{
    if (stripos($body, '<?php') !== false || str_contains($body, '<?=')) {
        return 'critical';
    }
    if (!$complete || $status === 0) {
        return 'blocked';
    }
    if ($missing) {
        return $status === 404 ? 'ok' : 'high';
    }
    $mime = strtolower(trim(explode(';', $type, 2)[0]));

    $validType = str_ends_with($path, '.css')
        ? $mime === 'text/css'
        : in_array($mime, ['application/javascript', 'text/javascript'], true);

    return $status === 200 && trim($body) !== '' && $validType
        ? 'ok' : 'high';
}

function caretakerCheckAssets(): int
{
    if (!extension_loaded('curl')) {
        echo "BLOCKED PHP cURL unavailable\n";
        return 2;
    }

    $paths = [
        '/assets/js/league.js' => true,
        '/assets/js/league.js?retired=955a9c12' => true,
        '/assets/js/ct-guard-check-955a9c12.js' => true,
        '/assets/css/ct-guard-check-955a9c12.css' => true,
        '/assets/js/main.js' => false,
        '/assets/css/demo.css' => false,
    ];
    $count = $blocked = $high = 0;
    foreach (['www.capetennis.co.za', 'capetennis.co.za'] as $host) {
        foreach ($paths as $path => $missing) {
            foreach ($missing ? ['normal', 'revalidate'] : ['revalidate'] as $mode) {
                $url = 'https://'.$host.$path;
                $body = '';
                $handle = curl_init($url);
                if ($handle === false || !curl_setopt_array($handle, [
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                        $remaining = 524288 - strlen($body);
                        $body .= substr($chunk, 0, $remaining);
                        return strlen($chunk) > $remaining ? 0 : strlen($chunk);
                    },
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_ENCODING => '',
                    CURLOPT_USERAGENT => 'CapeTennis-Caretaker/1.0',
                    CURLOPT_HTTPHEADER => $mode === 'normal' ? [] : ['Cache-Control: no-cache'],
                ])) {
                    echo "BLOCKED Unable to configure safe HTTPS request\n";
                    return 2;
                }
                $complete = curl_exec($handle) === true;
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                $type = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
                unset($handle);
                $verdict = caretakerAssetVerdict($status, $body, $complete, $missing, $type, $path);
                ++$count;
                if ($verdict !== 'ok') {
                    printf("%s %s %s %s HTTP %d bytes=%d\n", strtoupper($verdict), gmdate('c'), $url, $mode, $status, strlen($body));
                }
                unset($body);
                if ($verdict === 'critical') {
                    return 3;
                }
                $blocked += (int) ($verdict === 'blocked');
                $high += (int) ($verdict === 'high');
                if ($status === 0) {
                    break 2; // Skip further retries on an unreachable host.
                }
            }
        }
    }
    printf("Asset checks=%d high=%d blocked=%d\n", $count, $high, $blocked);
    return $high ? 1 : ($blocked ? 2 : 0);
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(caretakerCheckAssets());
}
