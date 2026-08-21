<?php

declare(strict_types=1);

namespace Kaidn;

/** What POST /v1/score returns. */
class ScoreResult extends Model
{
    /** @var string */
    public $event_id = '';

    /** @var float */
    public $score = 0.0;

    /** "allow", "review" or "block". Branch on this. @var string */
    public $verdict = 'allow';

    /**
     * Stable, machine-matchable names. Branch on these rather than the score,
     * which is bookkeeping and not a probability.
     *
     * @var array<int, string>
     */
    public $reasons = [];

    /** The same finding as a sentence, clear enough to send to a customer. */
    public $reason_text = '';

    /** @var array<int, Check> */
    public $checks = [];

    /** @var Device|null */
    public $device;

    /** Store as a first-party cookie on YOUR domain, send back next time. */
    public $device_token;

    /** @var Identity|null */
    public $identity;

    /** Dropped or malformed optional fields: reported, not rejected. @var array<int, string> */
    public $warnings = [];

    /**
     * Set by scoreWithCookie(): the ready-made Set-Cookie header value.
     *
     * Null when the API returned no token, in which case send nothing rather
     * than clearing a good cookie and demoting a known browser to a stranger.
     */
    public $set_cookie;

    public function isBlocked(): bool
    {
        return $this->verdict === 'block';
    }

    public function needsReview(): bool
    {
        return $this->verdict === 'review';
    }

    /** @param array<string, mixed> $data */
    public static function parse(array $data): self
    {
        /** @var self $r */
        $r = self::build($data);
        $r->checks = [];
        foreach (($data['checks'] ?? []) as $c) {
            $check = Check::from($c);
            if ($check !== null) {
                $r->checks[] = $check;
            }
        }
        $r->device = Device::from($data['device'] ?? null);
        $r->identity = Identity::from($data['identity'] ?? null);
        return $r;
    }
}
