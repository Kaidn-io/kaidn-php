<?php

declare(strict_types=1);

namespace Kaidn;

/** Server-side device profile. Present when the event carried a device_id. */
class Device extends Model
{
    /**
     * The RAW browser fingerprint. Useful for debugging, and it COLLIDES across
     * unrelated people, so never treat it as an identity. Use $resolvedId.
     *
     * @var string
     */
    public $id = '';

    /** The resolved device identity. This is the one that identifies a browser. */
    public $resolved_id;

    /** "deterministic" (a device token was replayed) or "probabilistic". */
    public $resolution;

    /** 1 = device token, 2 = fingerprint + network, 3 = neither, links nothing. */
    public $resolution_rung;

    /** Measured P(this identity covers more than one person), 0-1. */
    public $collision_risk;

    /** Whether collision_risk was measured for this platform, or is the average. */
    public $risk_measured;

    /** Set when a token was sent but unusable: usually a broken integration. */
    public $token_rejected;

    /**
     * Accounts on the raw fingerprint. Includes collisions, so it is NOT a
     * person count. Prefer $account_count_same_network when you have to justify
     * a decision to somebody.
     *
     * @var int
     */
    public $account_count = 0;

    /** Accounts on this fingerprint AND this network. The number you can defend. */
    public $account_count_same_network;

    /** @var int */
    public $distinct_ips = 0;

    /** @var bool */
    public $unique = true;

    public $connection_type;
    public $os;
    public $browser;
    public $mobile;
    public $is_headless;
    public $ua_consistent;
    public $is_emulated;
    public $is_noise_injected;
    public $is_tampered;
    public $is_context_mismatch;
    public $is_engine_mismatch;
    public $is_os_mismatch;
    public $timezone;

    /** @var bool */
    public $ja4 = false;

    public $ja4_known_tool;

    /** @param array<string, mixed>|null $data */
    public static function from(?array $data): ?self
    {
        return self::build($data);
    }
}
