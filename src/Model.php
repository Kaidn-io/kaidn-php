<?php

declare(strict_types=1);

namespace Kaidn;

/**
 * Base for every response object.
 *
 * ## Why these are objects and not arrays
 *
 * An array gives you no autocomplete and no typo protection: `$r['verdcit']`
 * is a silent null at 3am rather than something your editor underlines.
 *
 * ## Why they keep what they do not recognise
 *
 * Every response schema on the Kaidn API sets `additionalProperties: true`,
 * because a schema that omitted a field would silently delete it from the wire.
 * These models take the same position from the other end: an unrecognised key
 * is kept and reachable through `get()`, never dropped.
 *
 * That matters more than it sounds. It means a field the API adds next month
 * reaches your code on the version of this library you installed last year, so
 * upgrading is never the thing standing between you and a new signal.
 */
abstract class Model
{
    /**
     * Keys the server sent that this version of the library does not name yet.
     *
     * @var array<string, mixed>
     */
    public $extra = [];

    /**
     * Read a field by name, including one this version knows nothing about.
     *
     *     $r->get('some_signal_shipped_after_this_release');
     *
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        if (property_exists($this, $key)) {
            return $this->$key;
        }
        return $this->extra[$key] ?? $default;
    }

    /**
     * Build from a decoded JSON object, keeping the leftovers.
     *
     * @param array<string, mixed>|null $data
     * @return static|null
     */
    protected static function build(?array $data)
    {
        if ($data === null) {
            return null;
        }
        $obj = new static();
        foreach ($data as $key => $value) {
            if (property_exists($obj, $key) && $key !== 'extra') {
                $obj->$key = $value;
            } else {
                $obj->extra[$key] = $value;
            }
        }
        return $obj;
    }
}
