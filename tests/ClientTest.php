<?php

declare(strict_types=1);

namespace Kaidn\Tests;

use InvalidArgumentException;
use Kaidn\Client;
use Kaidn\CookieOptions;
use Kaidn\KaidnException;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * Tests run against a real local HTTP server, not a mock.
 *
 * A mocked transport only proves the code calls the mock. The parts that break
 * in somebody else's environment are headers, timeouts, retries and error
 * bodies, so these go over a real socket.
 */
final class ClientTest extends TestCase
{
    /** @var resource|null */
    private static $server;
    private static int $port = 8791;

    public static function setUpBeforeClass(): void
    {
        $docroot = sys_get_temp_dir() . '/kaidn-php-test';
        @mkdir($docroot);
        file_put_contents($docroot . '/router.php', <<<'ROUTER'
<?php
// Records what it was sent, replays a scripted response. State lives on disk
// because PHP's built-in server forks per request.
$dir = sys_get_temp_dir() . '/kaidn-php-test';
$seen = $dir . '/seen.json';
$script = $dir . '/script.json';

$log = file_exists($seen) ? json_decode(file_get_contents($seen), true) : [];
$log[] = [
    'method'  => $_SERVER['REQUEST_METHOD'],
    'path'    => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case(
        array_filter(getallheaders() ?: [], static fn($k) => true, ARRAY_FILTER_USE_KEY),
        CASE_LOWER
    ),
    'body'    => json_decode(file_get_contents('php://input') ?: 'null', true),
];
file_put_contents($seen, json_encode($log));

$steps = file_exists($script) ? json_decode(file_get_contents($script), true) : [];
$step = array_shift($steps) ?: ['status' => 200, 'body' => ['ok' => true]];
file_put_contents($script, json_encode($steps));

http_response_code($step['status']);
header('content-type: application/json');
foreach (($step['headers'] ?? []) as $k => $v) { header("$k: $v"); }
echo json_encode($step['body'] ?? []);
ROUTER
        );
        self::$server = proc_open(
            sprintf('php -S 127.0.0.1:%d %s/router.php', self::$port, $docroot),
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        // wait for it to accept connections
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', self::$port, $e, $s, 0.2);
            if ($c) { fclose($c); return; }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) { proc_terminate(self::$server); }
    }

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/kaidn-php-test';
        file_put_contents($dir . '/seen.json', '[]');
        $this->script([]);
    }

    /** @param array<int, array<string, mixed>> $steps */
    private function script(array $steps): void
    {
        file_put_contents(sys_get_temp_dir() . '/kaidn-php-test/script.json', json_encode($steps));
    }

    /** @return array<int, array<string, mixed>> */
    private function seen(): array
    {
        $raw = @file_get_contents(sys_get_temp_dir() . '/kaidn-php-test/seen.json');
        return json_decode($raw ?: '[]', true) ?: [];
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = []): Client
    {
        return new Client('kdn_live_test', $options + ['base_url' => 'http://127.0.0.1:' . self::$port]);
    }

    /** @return array<string, mixed> */
    private static function scoreBody(): array
    {
        return [
            'event_id' => 'evt_1',
            'score' => 95,
            'verdict' => 'block',
            'reasons' => ['datacenter_ip'],
            'reason_text' => 'The IP is a hosting provider address.',
            'checks' => [[
                'check' => 'ipRisk', 'key' => 'datacenterIp', 'weight' => 45,
                'reason' => 'datacenter_ip', 'message' => 'IP is a datacenter address',
                'evidence' => ['asn' => '16509'],
                'a_field_from_the_future' => true,
            ]],
            'device' => [
                'id' => 'raw-hash', 'resolved_id' => 'resolved-1',
                'resolution' => 'probabilistic', 'resolution_rung' => 2,
                'collision_risk' => 0.12, 'account_count' => 3,
                'account_count_same_network' => 1, 'ja4' => true,
                'some_signal_shipped_after_this_release' => 'keep me',
            ],
            'device_token' => 'v1.abc',
            'identity' => ['email_canonical' => 'ab@gmail.com', 'email_is_aliased' => true],
            'a_top_level_field_from_the_future' => 42,
        ];
    }

    public function testScoresAndExposesTheVerdict(): void
    {
        $this->script([['status' => 200, 'body' => self::scoreBody()]]);
        $r = $this->client()->score(['event' => 'signup', 'email' => 'a@b.com']);

        self::assertSame('block', $r->verdict);
        self::assertTrue($r->isBlocked());
        self::assertFalse($r->needsReview());
        self::assertSame('datacenterIp', $r->checks[0]->key);
        self::assertSame(['asn' => '16509'], $r->checks[0]->evidence);
        self::assertSame(1, $r->device->account_count_same_network);
        self::assertSame('ab@gmail.com', $r->identity->email_canonical);

        $sent = $this->seen()[0];
        self::assertSame('/v1/score', $sent['path']);
        self::assertSame('kdn_live_test', $sent['headers']['x-api-key']);
        self::assertStringStartsWith('kaidn-php/', $sent['headers']['user-agent']);
        self::assertSame(['event' => 'signup', 'email' => 'a@b.com'], $sent['body']);
    }

    public function testKeepsFieldsThisVersionDoesNotKnowAbout(): void
    {
        $this->script([['status' => 200, 'body' => self::scoreBody()]]);
        $r = $this->client()->score(['event' => 'signup']);

        self::assertSame(42, $r->get('a_top_level_field_from_the_future'));
        self::assertSame('keep me', $r->device->get('some_signal_shipped_after_this_release'));
        self::assertTrue($r->checks[0]->get('a_field_from_the_future'));
        self::assertSame('block', $r->get('verdict'));   // and known fields too
    }

    public function testSurfacesTheApiErrorMessage(): void
    {
        $this->script([['status' => 400, 'body' => ['error' => 'event is required']]]);
        $this->expectException(KaidnException::class);
        $this->expectExceptionMessage('event is required');
        $this->client(['retries' => 0])->score(['event' => '']);
    }

    public function testDoesNotRetryA4xx(): void
    {
        $this->script([['status' => 401, 'body' => ['error' => 'invalid api key']]]);
        try {
            $this->client(['retries' => 3])->score(['event' => 'signup']);
            self::fail('expected KaidnException');
        } catch (KaidnException $e) {
            self::assertSame(401, $e->getStatus());
            self::assertFalse($e->isRetryable());
        }
        self::assertCount(1, $this->seen());
    }

    public function testRetriesA429ThenSucceeds(): void
    {
        $this->script([
            ['status' => 429, 'body' => ['error' => 'slow down'], 'headers' => ['retry-after' => '0']],
            ['status' => 200, 'body' => self::scoreBody()],
        ]);
        $r = $this->client(['retries' => 2])->score(['event' => 'signup']);
        self::assertSame('block', $r->verdict);
        self::assertCount(2, $this->seen());
    }

    public function testRejectsAPublishableKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/publishable/');
        new Client('pk_live_abc');
    }

    public function testScoreWithCookieNeedsOptIn(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/cookie handling/');
        $this->client()->scoreWithCookie(['event' => 'signup']);
    }

    public function testFirstVisitMintsACookie(): void
    {
        $this->script([['status' => 200, 'body' => self::scoreBody()]]);
        $r = $this->client(['cookie' => new CookieOptions()])->scoreWithCookie(['event' => 'signup']);

        self::assertNotNull($r->set_cookie);
        self::assertStringStartsWith('__kdn=v1.abc', $r->set_cookie);
        self::assertStringContainsString('HttpOnly', $r->set_cookie);
        self::assertStringContainsString('Max-Age=34560000', $r->set_cookie);
        self::assertStringContainsString('Secure', $r->set_cookie);
    }

    public function testAReturningBrowserReplaysItsToken(): void
    {
        $this->script([['status' => 200, 'body' => self::scoreBody()]]);
        $this->client(['cookie' => new CookieOptions()])
            ->scoreWithCookie(['event' => 'login'], 'other=1; __kdn=v1.abc; another=2');
        self::assertSame('v1.abc', $this->seen()[0]['body']['device_token']);
    }

    public function testNoTokenBackMeansLeaveTheCookieAlone(): void
    {
        $body = self::scoreBody();
        unset($body['device_token']);
        $this->script([['status' => 200, 'body' => $body]]);
        $r = $this->client(['cookie' => new CookieOptions()])->scoreWithCookie(['event' => 'signup']);
        self::assertNull($r->set_cookie);
    }

    public function testSameSiteNoneForcesSecure(): void
    {
        $opts = new CookieOptions('__kdn', 400, null, '/', 'None', false);
        self::assertTrue($opts->secure);
        self::assertStringContainsString('Secure', $opts->buildHeader('x'));
    }

    public function testEveryKeyedEndpointIsReachable(): void
    {
        $this->script(array_fill(0, 12, ['status' => 200, 'body' => ['ok' => true]]));
        $c = $this->client();
        $c->score(['event' => 'signup']);
        $c->checkEmail('a@b.com');
        $c->checkIp('3.5.140.1');
        $c->checkPhone('+14155550123', 'US');
        $c->batchScore([['event' => 'signup']]);
        $c->lists();
        $c->listAdd('block', 'ip', '3.5.140.1');
        $c->listRemove(7);
        $c->label(['label' => 'fraud', 'event_id' => 'e1']);
        $c->forget(['email' => 'user@domain.com']);
        $c->config();
        $c->setConfig(['weights' => ['emailDisposable' => 80]]);

        $calls = array_map(
            static fn($x) => $x['method'] . ' ' . explode('?', $x['path'])[0],
            $this->seen()
        );
        self::assertSame([
            'POST /v1/score', 'POST /v1/check/email', 'POST /v1/check/ip', 'POST /v1/check/phone',
            'POST /v1/batch/score', 'GET /v1/lists', 'POST /v1/lists', 'DELETE /v1/lists/7',
            'POST /v1/label', 'POST /v1/forget', 'GET /v1/config', 'PUT /v1/config',
        ], $calls);
    }
}
