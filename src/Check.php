<?php

declare(strict_types=1);

namespace Kaidn;

/** One check that fired, with the numbers behind it. */
class Check extends Model
{
    /** @var string */
    public $check = '';

    /**
     * The config key that sets this check's weight, so a verdict tells you
     * exactly what to change in /v1/config to retune it next time.
     *
     * @var string|null
     */
    public $key;

    /** @var float */
    public $weight = 0.0;

    /** @var string */
    public $reason = '';

    /** @var string */
    public $message = '';

    /**
     * Free-form on purpose: each check attaches whatever it measured, and the
     * set differs per check.
     *
     * @var array<string, mixed>
     */
    public $evidence = [];

    /** @param array<string, mixed>|null $data */
    public static function from(?array $data): ?self
    {
        return self::build($data);
    }
}
