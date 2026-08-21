<?php

declare(strict_types=1);

namespace Kaidn;

/**
 * Server-side client for the Kaidn fraud and abuse scoring API.
 *
 *     $client = new Kaidn\Client();          // reads KAIDN_API_KEY
 *
 *     $r = $client->score([
 *         'event' => 'signup',
 *         'ip'    => $_SERVER['REMOTE_ADDR'],
 *         'email' => $email,
 *     ]);
 *
 *     if ($r->isBlocked()) {
 *         throw new Denied($r->reason_text);
 *     }
 *
 * NO COMPOSER DEPENDENCIES, matching @kaidn/sdk on built-in fetch and the
 * Python client on the standard library. This runs in a signup and checkout
 * path, so every package it pulled in would be one more thing that can break
 * someone's deploy or appear in their audit. It uses ext-curl, which is present
 * on effectively every PHP host including shared cPanel.
 *
 * PHP 7.4 is the floor on purpose. It is long past end of life upstream and it
 * is what a lot of the rewards and affiliate shops this sells into are actually
 * running: one of the live sites using Kaidn today is on 7.4.33. A client that
 * refuses to install is worse than one written without enums and promotion.
 */
class Client
{
    public const VERSION = '1.0.0';

    private const DEFAULT_BASE_URL = 'https://api.kaidn.io';
    private const DEFAULT_TIMEOUT = 10;
    private const DEFAULT_RETRIES = 2;

    /** @var string */
    private $apiKey;

    /** @var string */
    private $baseUrl;

    /** @var int */
    private $timeout;

    /** @var int */
    private $retries;

    /** @var CookieOptions|null */
    private $cookie;

    /**
     * @param string|null       $apiKey  defaults to the KAIDN_API_KEY environment variable
     * @param array<string,mixed> $options base_url, timeout, retries, cookie
     */
    public function __construct(?string $apiKey = null, array $options = [])
    {
        $key = $apiKey ?? getenv('KAIDN_API_KEY') ?: null;
        if (!$key) {
            throw new \InvalidArgumentException(
                'Kaidn\Client: no API key. Pass one, or set KAIDN_API_KEY. '
                . 'Get one free at https://kaidn.io/register'
            );
        }
        // A publishable key in a server client is a common and confusing
        // mistake: it cannot score, so without this check the failure arrives
        // later as an opaque 401 whose stack trace points nowhere useful.
        if (strpos($key, 'pk_') === 0) {
            throw new \InvalidArgumentException(
                'Kaidn\Client: that looks like a publishable tracker key (pk_...), which can '
                . 'only send fingerprints from a browser. This client needs your SECRET key.'
            );
        }
        $this->apiKey = $key;
        $this->baseUrl = rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/');
        $this->timeout = (int) ($options['timeout'] ?? self::DEFAULT_TIMEOUT);
        $this->retries = (int) ($options['retries'] ?? self::DEFAULT_RETRIES);
        // Off unless you ask. Storing something on a visitor's device is your
        // decision under ePrivacy, not this library's to assume.
        $this->cookie = $options['cookie'] ?? null;
    }

    // ---- scoring --------------------------------------------------------

    /**
     * Score one thing that just happened.
     *
     * `event` is the only required key and the name is yours to choose:
     * "signup", "login", "cashout", "trial_start". Send whatever else you
     * already collect; the answer sharpens as you send more. Unknown keys are
     * passed through untouched, so a field the API gains later works without
     * waiting for a release of this library.
     *
     * @param array<string, mixed> $event
     */
    public function score(array $event): ScoreResult
    {
        return ScoreResult::parse($this->request('POST', '/v1/score', $event));
    }

    /**
     * Score an event and carry the device identity across visits: rung 1.
     *
     * Pass the request's raw Cookie header. If it holds a token from a previous
     * visit it is replayed, and the identity comes back "deterministic":
     * remembered, rather than inferred from a fingerprint that collides. The
     * result carries `set_cookie`, the header value for you to send back.
     *
     *     $client = new Kaidn\Client(null, ['cookie' => new Kaidn\CookieOptions()]);
     *
     *     $r = $client->scoreWithCookie(
     *         ['event' => 'signup', 'email' => $email],
     *         $_SERVER['HTTP_COOKIE'] ?? null
     *     );
     *     if ($r->set_cookie !== null) {
     *         header('Set-Cookie: ' . $r->set_cookie, false);
     *     }
     *
     * @param array<string, mixed> $event
     */
    public function scoreWithCookie(array $event, ?string $cookieHeader = null): ScoreResult
    {
        if ($this->cookie === null) {
            throw new \LogicException(
                'scoreWithCookie() needs cookie handling enabled. Pass '
                . "['cookie' => new Kaidn\\CookieOptions()] once you have decided a first-party "
                . 'cookie is appropriate for your site. '
                . 'See https://kaidn.io/docs/concepts#device-token'
            );
        }
        // An explicit device_token on the event wins: the caller may hold one on
        // their own user record and knows something we do not.
        $token = $event['device_token'] ?? $this->cookie->readToken($cookieHeader);
        if ($token) {
            $event['device_token'] = $token;
        }

        $r = $this->score($event);

        // No token back means nothing to store. Do NOT clear what is already
        // there: dropping a good cookie demotes a known browser to a stranger.
        if (!empty($r->device_token)) {
            $r->set_cookie = $this->cookie->buildHeader($r->device_token);
        }
        return $r;
    }

    // ---- single-entity lookups -----------------------------------------

    /** Judge one address on its own, without recording an event. */
    public function checkEmail(string $email): CheckResult
    {
        return CheckResult::parse($this->request('POST', '/v1/check/email', ['email' => $email]), 'email');
    }

    /** Judge one IP: datacenter, proxy, VPN, Tor, geolocation. */
    public function checkIp(string $ip): CheckResult
    {
        return CheckResult::parse($this->request('POST', '/v1/check/ip', ['ip' => $ip]), 'ip');
    }

    /** Judge one phone number: validity, VOIP, disposable, line type. */
    public function checkPhone(string $phone, ?string $country = null): CheckResult
    {
        $body = ['phone' => $phone];
        if ($country !== null) {
            $body['country'] = $country;
        }
        return CheckResult::parse($this->request('POST', '/v1/check/phone', $body), 'phone');
    }

    // ---- bulk -----------------------------------------------------------

    /**
     * Score many events at once. One unit of quota per ROW, same as a single
     * call, and the API caps a request at 1000 rows: chunk anything larger.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public function batchScore(array $rows): array
    {
        return $this->request('POST', '/v1/batch/score', ['rows' => $rows]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public function batchCheck(string $kind, array $rows): array
    {
        return $this->request('POST', '/v1/batch/check/' . $kind, ['rows' => $rows]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public function batchLists(array $rows): array
    {
        return $this->request('POST', '/v1/batch/lists', ['rows' => $rows]);
    }

    // ---- allow / blocklists ---------------------------------------------

    /** @return array<string, mixed> */
    public function lists(): array
    {
        return $this->request('GET', '/v1/lists');
    }

    /**
     * Add one entry. $list is "allow" or "block"; $type is ip, email, device
     * or user. A blocklisted entity scores 100 and blocks instantly; an
     * allowlisted one always passes. Blocks beat allows.
     *
     * @return array<string, mixed>
     */
    public function listAdd(string $list, string $type, string $value): array
    {
        return $this->request('POST', '/v1/lists', ['list' => $list, 'type' => $type, 'value' => $value]);
    }

    /**
     * @param int|string $id
     * @return array<string, mixed>
     */
    public function listRemove($id): array
    {
        return $this->request('DELETE', '/v1/lists/' . rawurlencode((string) $id));
    }

    // ---- feedback + privacy ---------------------------------------------

    /**
     * Report the real outcome: "fraud", "chargeback" or "legit".
     *
     * "legit" marks your own false positive. It suppresses that entity for you
     * and never lowers anyone else's risk, so nobody can launder a fraudster
     * clean for the rest of the network.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function label(array $input): array
    {
        return $this->request('POST', '/v1/label', $input);
    }

    /**
     * GDPR / DSAR erasure. Pass any of email, ip, device_id.
     *
     * Local to your account, and it never scrubs the cross-operator graph,
     * because letting a ring erase its own network flags would make the graph
     * worthless. Every forget lands in the suppression audit below, so a
     * socially-engineered erasure is visible afterwards instead of silent.
     *
     * @param array<string, mixed> $entities
     * @return array<string, mixed>
     */
    public function forget(array $entities): array
    {
        return $this->request('POST', '/v1/forget', $entities);
    }

    /**
     * The audit of every forget and every "legit" label. Values are one-way
     * hashes, never raw PII.
     *
     * @return array<string, mixed>
     */
    public function suppressions(?int $limit = null): array
    {
        return $this->request('GET', '/v1/suppressions', null, ['limit' => $limit]);
    }

    // ---- reading your own data ------------------------------------------

    /**
     * @param array<string, mixed> $query limit, offset, verdict, event
     * @return array<string, mixed>
     */
    public function events(array $query = []): array
    {
        return $this->request('GET', '/v1/events', null, $query);
    }

    /** @return array<string, mixed> */
    public function stats(?int $windowHours = null): array
    {
        return $this->request('GET', '/v1/stats', null, ['window_hours' => $windowHours]);
    }

    // ---- account ---------------------------------------------------------

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->request('GET', '/v1/config');
    }

    /**
     * Replace your weight/threshold overrides. You store only what you CHANGE;
     * everything else keeps inheriting Kaidn's tuned defaults.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function setConfig(array $overrides): array
    {
        return $this->request('PUT', '/v1/config', $overrides);
    }

    /** @return array<string, mixed> */
    public function graphSharing(bool $enabled): array
    {
        return $this->request('POST', '/auth/graph-sharing', ['enabled' => $enabled]);
    }

    /** Public liveness plus the size of every loaded intel dataset. @return array<string, mixed> */
    public function health(): array
    {
        return $this->request('GET', '/v1/health');
    }

    // ---- transport -------------------------------------------------------

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, mixed>|null $query
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?array $query = null): array
    {
        $url = $this->baseUrl . $path;
        if ($query) {
            $clean = [];
            foreach ($query as $k => $v) {
                if ($v !== null && $v !== '') {
                    $clean[$k] = $v;
                }
            }
            if ($clean) {
                $url .= '?' . http_build_query($clean);
            }
        }

        $headers = [
            'x-api-key: ' . $this->apiKey,
            'user-agent: kaidn-php/' . self::VERSION,
            'accept: application/json',
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body);
            $headers[] = 'content-type: application/json';
        }

        $last = null;
        for ($attempt = 0; $attempt <= $this->retries; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => $this->timeout,
                CURLOPT_HEADER => true,
            ]);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }

            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($errno !== 0 || $raw === false) {
                // status 0 keeps "the request never got an answer" distinct from
                // "the server answered and said no", which are different bugs.
                $error = new KaidnException(0, $curlError !== '' ? $curlError : 'network error');
                $retryAfter = null;
            } else {
                $rawHeaders = substr((string) $raw, 0, $headerSize);
                $text = substr((string) $raw, $headerSize);
                if ($status >= 200 && $status < 300) {
                    $decoded = json_decode($text === '' ? '{}' : $text, true);
                    return is_array($decoded) ? $decoded : [];
                }
                $error = new KaidnException($status, self::errorMessage($text, $status), json_decode($text, true));
                $retryAfter = self::retryAfter($rawHeaders);
            }

            if ($error->isRetryable() && $attempt < $this->retries) {
                $last = $error;
                usleep((int) (($retryAfter ?? self::backoff($attempt)) * 1000000));
                continue;
            }
            throw $error;
        }
        throw $last ?? new KaidnException(0, 'request failed');
    }

    /** Prefer the API's own {"error": ...} string over a generic status. */
    private static function errorMessage(string $text, int $status): string
    {
        $parsed = json_decode($text, true);
        if (is_array($parsed) && isset($parsed['error']) && is_string($parsed['error'])) {
            return $parsed['error'];
        }
        $trimmed = substr($text, 0, 300);
        return $trimmed !== '' ? $trimmed : "request failed ($status)";
    }

    /** Honour Retry-After when the server sends one. It knows better than we do. */
    private static function retryAfter(string $rawHeaders): ?float
    {
        if (preg_match('/^retry-after:\s*([0-9.]+)/mi', $rawHeaders, $m)) {
            return max(0.0, (float) $m[1]);
        }
        return null;
    }

    /**
     * Exponential with jitter. The jitter matters: without it every client that
     * got rate-limited at the same moment retries at the same moment.
     */
    private static function backoff(int $attempt): float
    {
        return 0.25 * (2 ** $attempt) + (random_int(0, 100) / 1000);
    }
}
