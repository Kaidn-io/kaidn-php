<?php

declare(strict_types=1);

namespace Kaidn;

use RuntimeException;

/**
 * The one exception this client throws.
 *
 * Thrown on any non-2xx response, and on a network or timeout failure with
 * `getStatus() === 0`. The message is the API's own `{"error": ...}` string
 * when it sent one, so the first thing a developer reads is what the server
 * actually said rather than a wrapper's paraphrase of it.
 *
 * Quota exhaustion arrives as status 429. Check for it explicitly if you want
 * to prompt an upgrade rather than back off:
 *
 *     try {
 *         $r = $client->score(['event' => 'signup', 'email' => $email]);
 *     } catch (KaidnException $e) {
 *         if ($e->getStatus() === 429) {
 *             notify_ops('Kaidn quota exhausted');
 *         }
 *         throw $e;
 *     }
 */
class KaidnException extends RuntimeException
{
    /** @var int */
    private $status;

    /** @var mixed */
    private $body;

    /**
     * @param mixed $body the decoded JSON error body, when the response had one
     */
    public function __construct(int $status, string $message, $body = null)
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->body = $body;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** @return mixed */
    public function getBody()
    {
        return $this->body;
    }

    /**
     * True when the failure is transient and worth retrying: a network error, a
     * timeout, a rate limit, or a 5xx.
     *
     * A 4xx is not. A bad key or a malformed body fails identically the second
     * time, and retrying only spends your quota and delays the error reaching
     * whoever can fix it.
     */
    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
