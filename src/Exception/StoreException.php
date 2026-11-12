<?php
declare(strict_types=1);

namespace gCore\gNode\Exception;

/**
 * StoreException - a STORE read-back that did not produce an answer
 *
 * `getReason()` says which party said no, so a caller can tell a wrong request from a
 * missing grant from a STORE that is down:
 *
 * - `invalid`     the request was refused here, before anything was sent
 * - `denied`      the relay refused reach (labels, layer, environment, deny)
 * - `unroutable`  the relay found no placement of STORE, or failed to forward
 * - `not_served`  STORE does not serve that kind's namespace over the relay
 * - `refused`     STORE refused the request (malformed kind, unknown command, no adapter)
 * - `retry`       every adapter keeping the kind failed this time
 * - `timeout`     no answer within the wait
 * - `unreachable` the command could not be written
 * - `malformed`   an answer without the shape the command promises
 *
 * @package gCore\gNode\Exception
 */
class StoreException extends gNodeException
{
    public const INVALID = 'invalid';
    public const DENIED = 'denied';
    public const UNROUTABLE = 'unroutable';
    public const NOT_SERVED = 'not_served';
    public const REFUSED = 'refused';
    public const RETRY = 'retry';
    public const TIMEOUT = 'timeout';
    public const UNREACHABLE = 'unreachable';
    public const MALFORMED = 'malformed';

    /** @var string */
    private $reason;

    public function __construct(string $message, string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = $reason;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** Whether the same request may succeed later without anyone changing anything. */
    public function isRetryable(): bool
    {
        return in_array($this->reason, [self::UNROUTABLE, self::RETRY, self::TIMEOUT, self::UNREACHABLE], true);
    }
}
