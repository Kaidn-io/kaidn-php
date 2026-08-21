<?php

declare(strict_types=1);

namespace Kaidn;

/** Dedupe keys derived from the event's identifiers. */
class Identity extends Model
{
    /**
     * Every alias of one mailbox collapses to this. Dedupe on it rather than on
     * the address the user typed, and one inbox stops being several people.
     *
     * @var string
     */
    public $email_canonical = '';

    /** @var bool */
    public $email_is_aliased = false;

    /** @var array<int, string> */
    public $email_alias_tricks = [];

    /** @param array<string, mixed>|null $data */
    public static function from(?array $data): ?self
    {
        return self::build($data);
    }
}
