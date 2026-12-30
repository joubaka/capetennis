<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/scripts/check-caretaker-assets.php';

final class CaretakerAssetGuardTest extends TestCase
{
    #[DataProvider('responses')]
    public function test_asset_verdict(
        int $status,
        string $body,
        bool $complete,
        bool $missing,
        string $type,
        string $expected,
        string $path = '/main.js',
    ): void {
        self::assertSame($expected, \caretakerAssetVerdict($status, $body, $complete, $missing, $type, $path));
    }

    public static function responses(): iterable
    {
        $js = 'application/javascript';
        $css = 'text/css';
        $html = 'text/html';

        yield 'PHP in a 404 body' => [404, 'Not found <?pHp echo 1;', true, true, $html, 'critical'];
        yield 'short echo in a truncated response' => [404, 'prefix <?= 1', false, true, $html, 'critical'];
        yield 'PHP before connection failure' => [0, 'prefix <?PHP', false, false, $js, 'critical'];
        yield 'PHP in a real script' => [200, 'const x = 1; <?php', true, false, $js, 'critical'];
        yield 'short echo in a real stylesheet' => [200, 'body{} <?= 1 ?>', true, false, $css, 'critical'];

        yield 'incomplete missing asset' => [404, '', false, true, $html, 'blocked'];
        yield 'incomplete script' => [200, 'const x =', false, false, $js, 'blocked'];
        yield 'no HTTP status' => [0, '', true, true, '', 'blocked'];

        yield 'missing asset redirected' => [302, '', true, true, $html, 'high'];
        yield 'missing asset served' => [200, 'body{}', true, true, $css, 'high'];
        yield 'missing asset server error' => [500, 'Error', true, true, $html, 'high'];
        yield 'real script missing' => [404, 'Not found', true, false, $js, 'high'];
        yield 'real stylesheet redirected' => [301, 'body{}', true, false, $css, 'high'];
        yield 'partial HTTP response' => [206, 'body{}', true, false, $css, 'high'];
        yield 'empty script' => [200, '', true, false, $js, 'high'];
        yield 'empty stylesheet' => [200, '', true, false, $css, 'high'];
        yield 'HTML fallback' => [200, '<html></html>', true, false, $html, 'high'];
        yield 'no content type' => [200, 'body{}', true, false, '', 'high'];

        yield 'empty 404' => [404, '', true, true, '', 'ok'];
        yield 'normal 404' => [404, '<h1>Not found</h1>', true, true, $html, 'ok'];
        yield 'normal script' => [200, 'const x = 1;', true, false, $js, 'ok'];
        yield 'normal stylesheet' => [200, 'body{}', true, false, $css, 'ok', '/demo.css'];
        yield 'JS served as CSS' => [200, 'body{}', true, false, $css, 'high'];
        yield 'CSS served as JS' => [200, 'x', true, false, $js, 'high', '/demo.css'];
        yield 'JS MIME parameters' => [200, 'x', true, false, 'text/javascript; charset=utf-8', 'ok'];
    }
}
