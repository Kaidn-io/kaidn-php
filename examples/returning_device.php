<?php

/**
 * Rung 1: recognise a returning browser instead of guessing at it.
 *
 *   export KAIDN_API_KEY=kdn_live_...
 *   php examples/returning_device.php
 *
 * WHY IT MATTERS. A browser fingerprint is not a person. On production traffic
 * one iOS Safari fingerprint covers 2.30 different people, so an identity
 * inferred from one carries a measurable error rate, reported as
 * collision_risk. A token removes the guess: Kaidn hands you an opaque signed
 * value, your server stores it as a cookie on your own domain, and the next
 * visit is REMEMBERED rather than inferred.
 *
 *   rung 3   nothing to go on, links nothing
 *   rung 2   fingerprint + network, the default. 0.01-0.21 collision risk
 *   rung 1   a token you replayed. 0.01, and it survives a network change
 *
 * Two visits by the same browser are simulated below, so you can watch the rung
 * change without wiring up a framework.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Kaidn\Client;
use Kaidn\CookieOptions;
use Kaidn\KaidnException;
use Kaidn\ScoreResult;

if (in_array('--dry-run', $argv, true)) {
    echo "dry run: autoloads fine, no call made\n";
    exit(0);
}

const DEVICE = 'fp_the_same_browser_both_times';

function show(string $label, ScoreResult $r): void
{
    echo "  $label\n";
    $d = $r->device;
    if (!$d) {
        echo "    no device block (send a device_id to get one)\n";
        return;
    }
    printf("    resolution      %s  (rung %s)\n", $d->resolution, $d->resolution_rung);
    printf("    resolved_id     %s\n", $d->resolved_id);
    printf("    collision_risk  %s\n", $d->collision_risk);
    if ($d->resolution === 'deterministic') {
        echo "    -> we have seen THIS browser before. Not something that hashes like it.\n";
    }
}

// Cookie handling is off unless you ask for it. Storing something on a
// visitor's device needs consent or a strict-necessity basis under the ePrivacy
// Directive, and that is your call to make, not this library's.
$client = new Client(null, ['cookie' => new CookieOptions()]);

try {
    // ---- visit one: no cookie yet -------------------------------------
    $first = $client->scoreWithCookie(
        ['event' => 'signup', 'ip' => '3.5.140.1', 'device_id' => DEVICE],
        null
    );
    show('visit 1, nothing to replay:', $first);

    if ($first->set_cookie === null) {
        echo "\n  no token returned, so nothing to store. Stop here.\n";
        exit(0);
    }

    printf("\n  your server sends: Set-Cookie: %s...\n", substr($first->set_cookie, 0, 58));
    echo "    HttpOnly, because your server reads it and page scripts never should\n";
    echo "    Max-Age is 400 days, which only a FIRST-party cookie gets. A cookie set\n";
    echo "    by a vendor's own infrastructure is capped at 7 days on Safari.\n";

    // ---- visit two: the browser sends it back --------------------------
    // In a real app this is $_SERVER['HTTP_COOKIE'].
    $returning = '__kdn=' . $first->device_token;

    $second = $client->scoreWithCookie(
        ['event' => 'login', 'ip' => '81.2.69.142', 'device_id' => DEVICE],
        $returning
    );
    echo "\n";
    show('visit 2, token replayed (and note the IP CHANGED):', $second);
} catch (KaidnException $e) {
    printf("kaidn unavailable (%d): %s\n", $e->getStatus(), $e->getMessage());
    exit(0);
}

echo "\n  The network changed between the two visits, which is exactly what\n";
echo "  splits a rung-2 identity in half. The token did not care.\n";
