<?php

/**
 * Score a signup and branch on the answer. The whole integration is this small.
 *
 *   export KAIDN_API_KEY=kdn_live_...
 *   php examples/score_signup.php
 *
 * Pass --dry-run to check the example still loads without spending quota, which
 * is what CI does.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Kaidn\Client;
use Kaidn\KaidnException;

if (in_array('--dry-run', $argv, true)) {
    echo "dry run: autoloads fine, no call made\n";
    exit(0);
}

$client = new Client();

// 3.5.140.1 is an AWS address, so this scores as a datacenter signup and the
// example has something to show. A real one would be $_SERVER['REMOTE_ADDR'].
try {
    $r = $client->score([
        'event' => 'signup',
        'user_id' => 'u_1042',
        'ip' => '3.5.140.1',
        'email' => 'a.b+promo@googlemail.com',
        'device_id' => 'fp_from_kaidn_fp_in_the_browser',
    ]);
} catch (KaidnException $e) {
    // Fail OPEN. An outage in your fraud vendor must never become an outage in
    // your signup form.
    printf("kaidn unavailable (%d): %s. Letting the signup through.\n", $e->getStatus(), $e->getMessage());
    exit(0);
}

printf("%s  score %d/100\n", strtoupper($r->verdict), $r->score);
printf("  %s\n\n", $r->reason_text);

echo "  what fired, and the key you would edit to retune it:\n";
foreach ($r->checks as $c) {
    printf("    %-22s +%-4d %-16s %s\n", $c->reason, $c->weight, $c->key ?? '', json_encode($c->evidence));
}

if ($r->identity) {
    // Every alias of one mailbox collapses to this. Dedupe on it, not on the
    // address they typed, and one inbox stops being several people.
    printf("\n  dedupe key: %s\n", $r->identity->email_canonical);
}

if ($r->device) {
    $d = $r->device;
    printf("\n  device identity: %s (rung %s)\n", $d->resolved_id, $d->resolution_rung);
    printf("    collision risk: %s\n", $d->collision_risk);
    printf("    accounts on this fingerprint:        %d\n", $d->account_count);
    printf("    ...and on this network (defensible): %s\n", $d->account_count_same_network);
}

if ($r->isBlocked()) {
    echo "\n-> deny, with a generic message. A specific one teaches the next attempt.\n";
} elseif ($r->needsReview()) {
    echo "\n-> create the account, withhold the rewards, queue it for a human.\n";
} else {
    echo "\n-> proceed.\n";
}
