<?php

declare(strict_types=1);

namespace Kaidn;

/** An enrichment report. Open by design: read anything with get(). */
class Report extends Model
{
    /** @var float */
    public $fraud_score = 0.0;

    /** @param array<string, mixed>|null $data */
    public static function from(?array $data): ?self
    {
        return self::build($data);
    }
}
