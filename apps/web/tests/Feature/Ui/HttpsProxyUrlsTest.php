<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Task W-030 (lead review Z-1): the app is served behind the shared edge proxy, which terminates TLS
 * and forwards plain HTTP. With trusted proxies the generated URLs must be https; a forwarded header
 * from an untrusted peer must be ignored, otherwise the header could be spoofed from the outside.
 *
 * The request is built directly (not through the test HTTP client) so that REMOTE_ADDR is the value
 * under test: TrustProxies decides on exactly that address.
 */
final class HttpsProxyUrlsTest extends TestCase
{
    private const PROXY = '172.18.0.1';      // Docker gateway: the address the edge proxy appears as
    private const OUTSIDER = '203.0.113.9';  // nobody trusts this one

    private function handle(string $remoteAddr, string $uri = '/login'): array
    {
        $kernel = $this->app->make(Kernel::class);

        $request = Request::create($uri, 'GET', [], [], [], [
            'REMOTE_ADDR' => $remoteAddr,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'memeos.local',
        ]);

        $response = $kernel->handle($request);

        return [$request, $response];
    }

    public function test_assets_are_https_when_the_trusted_proxy_forwards_https(): void
    {
        [$request, $response] = $this->handle(self::PROXY);

        self::assertTrue($request->isSecure(), 'a trusted proxy may report https');
        self::assertSame('memeos.local', $request->getHost());
        self::assertSame(200, $response->getStatusCode());

        $html = (string) $response->getContent();
        self::assertStringContainsString('/build/assets/', $html, 'assets are rendered');
        self::assertStringContainsString('https://memeos.local/build/', $html, 'assets must be https');
        self::assertStringNotContainsString('http://memeos.local/build/', $html, 'no plain-http asset URLs');
    }

    public function test_forwarded_proto_from_an_untrusted_peer_is_ignored(): void
    {
        [$request] = $this->handle(self::OUTSIDER);

        self::assertFalse($request->isSecure(), 'the forwarded scheme must be ignored');
        self::assertNotSame('memeos.local', $request->getHost(), 'the forwarded host must be ignored');
    }

    public function test_trusted_proxy_list_is_explicit_and_never_a_wildcard(): void
    {
        $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

        self::assertStringContainsString('trustProxies(at: $trustedProxies)', $bootstrap);
        self::assertStringContainsString('TRUSTED_PROXIES', $bootstrap);
        self::assertStringNotContainsString("trustProxies(at: '*')", $bootstrap);
    }
}
