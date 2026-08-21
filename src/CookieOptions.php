<?php

declare(strict_types=1);

namespace Kaidn;

/**
 * How the Set-Cookie header for the device token is built.
 *
 * ## What the token is for
 *
 * A browser fingerprint is not a person. On production traffic one iOS Safari
 * fingerprint covers 2.30 different people, so an identity inferred from one
 * carries a measurable error rate, reported as collision_risk. A token removes
 * the guess: Kaidn returns an opaque signed value, your server stores it as a
 * cookie on your own domain, and the next visit is REMEMBERED rather than
 * inferred.
 *
 * ## Why YOUR server has to set it
 *
 * Browsers judge a cookie by the domain that sent Set-Cookie, not by whose
 * value it carries. Set from your backend on your own domain it is genuinely
 * first-party and lasts about 400 days. Anything a vendor sets from its own
 * infrastructure is capped at 7 days on Safari, including the CNAME'd "custom
 * subdomain" arrangements other vendors ask you to configure. So there is no
 * DNS record to add here and no proxy to run.
 *
 * ## Why it is off unless you ask
 *
 * Storing something on a visitor's device needs either consent or a
 * strict-necessity justification under the ePrivacy Directive, and GDPR
 * legitimate interest does not substitute for it. Whether an anti-fraud cookie
 * is strictly necessary is genuinely unsettled, so this library will not assume
 * it for you. You are the controller: the cookie is set by your server, on your
 * domain, and belongs in your cookie policy.
 */
class CookieOptions
{
    public const DEFAULT_NAME = '__kdn';
    public const DEFAULT_MAX_AGE_DAYS = 400;

    /** @var string */
    public $name;

    /** @var int */
    public $maxAgeDays;

    /** @var string|null */
    public $domain;

    /** @var string */
    public $path;

    /** @var string */
    public $sameSite;

    /** @var bool */
    public $secure;

    public function __construct(
        string $name = self::DEFAULT_NAME,
        int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS,
        ?string $domain = null,
        string $path = '/',
        string $sameSite = 'Lax',
        bool $secure = true
    ) {
        $this->name = $name;
        $this->maxAgeDays = $maxAgeDays;
        $this->domain = $domain;
        $this->path = $path;
        $this->sameSite = $sameSite;
        // Browsers ignore SameSite=None on a non-Secure cookie, so asking for
        // one without the other produces a cookie that is silently dropped.
        $this->secure = $sameSite === 'None' ? true : $secure;
    }

    /** Build the Set-Cookie header value for a token. */
    public function buildHeader(string $value): string
    {
        $parts = [
            $this->name . '=' . rawurlencode($value),
            'Path=' . $this->path,
            'Max-Age=' . max(0, (int) ($this->maxAgeDays * 24 * 60 * 60)),
            // HttpOnly always. Your server reads the token and page scripts
            // never should, so exposing it to JavaScript adds risk for nothing.
            'HttpOnly',
            'SameSite=' . $this->sameSite,
        ];
        if ($this->domain !== null) {
            $parts[] = 'Domain=' . $this->domain;
        }
        if ($this->secure) {
            $parts[] = 'Secure';
        }
        return implode('; ', $parts);
    }

    /** Pull the device token out of a raw Cookie: header, if it is there. */
    public function readToken(?string $cookieHeader): ?string
    {
        if ($cookieHeader === null || $cookieHeader === '') {
            return null;
        }
        foreach (explode(';', $cookieHeader) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false || $eq === 0) {
                continue;
            }
            $name = trim(substr($part, 0, $eq));
            if ($name !== $this->name) {
                continue;
            }
            $raw = trim(substr($part, $eq + 1));
            return $raw === '' ? null : rawurldecode($raw);
        }
        return null;
    }
}
