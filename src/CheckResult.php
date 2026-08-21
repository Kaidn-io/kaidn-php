<?php

declare(strict_types=1);

namespace Kaidn;

/**
 * What POST /v1/check/{email,ip,phone} returns.
 *
 * The report is deliberately open: the field set is large, differs per
 * identifier, and grows as intel sources are added. `fraud_score` is the only
 * guarantee, and everything else is reachable through the report's `get()`.
 */
class CheckResult extends Model
{
    /** @var Report|null */
    public $report;

    /** @var array<string, mixed> */
    public $reputation = [];

    /** @var string */
    public $summary = '';

    /** Shortcut for the one field every report guarantees. */
    public function fraudScore(): float
    {
        return $this->report ? (float) $this->report->fraud_score : 0.0;
    }

    /**
     * @param array<string, mixed> $data
     * @param string $kind "email", "ip" or "phone": the key the report sits under
     */
    public static function parse(array $data, string $kind): self
    {
        $obj = new self();
        $obj->report = Report::from($data[$kind] ?? []);
        $obj->reputation = $data['reputation'] ?? [];
        $obj->summary = $data['summary'] ?? '';
        foreach ($data as $k => $v) {
            if (!in_array($k, [$kind, 'reputation', 'summary'], true)) {
                $obj->extra[$k] = $v;
            }
        }
        return $obj;
    }
}
