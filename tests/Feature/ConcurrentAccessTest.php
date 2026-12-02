<?php

declare(strict_types=1);

use Grazulex\ShareLink\Http\Controllers\ShareLinkController;
use Grazulex\ShareLink\Http\Middleware\EnsureShareLinkIsValid;
use Grazulex\ShareLink\Models\ShareLink;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

function concurrentAccessFile(string $contents = 'secret'): string
{
    $path = tempnam(sys_get_temp_dir(), 'sl-concurrent-');
    file_put_contents($path, $contents);

    return $path;
}

/**
 * Runs request A through the middleware, lets request B complete while A sits
 * between validation and delivery, then lets A continue: two concurrent requests.
 *
 * @param  array<string, string>  $headers
 */
function interleavedAccess(Tests\TestCase $test, ShareLink $link, int $expectedStatusOfB = 200, array $headers = []): Response
{
    $request = Request::create('/share/'.$link->token, 'GET');
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }
    $request->setRouteResolver(fn () => (new Route('GET', 'share/{token}', []))->bind($request));

    return (new EnsureShareLinkIsValid())->handle($request, function (Request $r) use ($test, $link, $headers, $expectedStatusOfB) {
        $test->withHeaders($headers)->get('/share/'.$link->token)->assertStatus($expectedStatusOfB);

        return app(ShareLinkController::class)->show($r, $link->token);
    });
}

it('serves a burn-after-reading link only once to concurrent requests', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(),
        'token' => 'race-burn-'.bin2hex(random_bytes(6)),
        'max_clicks' => 1,
        'metadata' => ['burn_after_reading' => true],
    ]);

    $response = interleavedAccess($this, $link);

    expect($response->getStatusCode())->toBe(410);
    $fresh = $link->fresh();
    expect($fresh->click_count)->toBe(1)
        ->and($fresh->revoked_at)->not->toBeNull();
});

it('serves a flag-only burn-after-reading link only once to concurrent requests', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(),
        'token' => 'race-flag-'.bin2hex(random_bytes(6)),
        'metadata' => ['burn_after_reading' => true],
    ]);

    $response = interleavedAccess($this, $link);

    expect($response->getStatusCode())->toBe(410)
        ->and($link->fresh()->click_count)->toBe(1);
});

it('does not exceed max_clicks with concurrent requests', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(),
        'token' => 'race-clicks-'.bin2hex(random_bytes(6)),
        'max_clicks' => 1,
    ]);

    $response = interleavedAccess($this, $link);

    expect($response->getStatusCode())->toBe(429)
        ->and(json_decode((string) $response->getContent(), true)['code'])->toBe('sharelink.limit_reached')
        ->and($link->fresh()->click_count)->toBe(1);
});

it('does not exceed max_downloads with concurrent requests', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(),
        'token' => 'race-dl-'.bin2hex(random_bytes(6)),
        'metadata' => ['max_downloads' => 1],
    ]);

    $response = interleavedAccess($this, $link);

    expect($response->getStatusCode())->toBe(429)
        ->and(json_decode((string) $response->getContent(), true)['code'])->toBe('sharelink.download_limit_reached')
        ->and($link->fresh()->download_count)->toBe(1);
});

it('does not exceed max_downloads with concurrent ranged requests', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(str_repeat('x', 4096)),
        'token' => 'race-dl-range-'.bin2hex(random_bytes(6)),
        'metadata' => ['max_downloads' => 1],
    ]);

    $response = interleavedAccess($this, $link, 206, ['Range' => 'bytes=0-99']);

    expect($response->getStatusCode())->toBe(429)
        ->and($link->fresh()->download_count)->toBe(1);
});

it('still allows every access below the click limit', function (): void {
    $link = ShareLink::create([
        'resource' => concurrentAccessFile(),
        'token' => 'race-ok-'.bin2hex(random_bytes(6)),
        'max_clicks' => 2,
    ]);

    $response = interleavedAccess($this, $link);

    expect($response->getStatusCode())->toBe(200)
        ->and($link->fresh()->click_count)->toBe(2);
    $this->get('/share/'.$link->token)->assertStatus(429);
});
