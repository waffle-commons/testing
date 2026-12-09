<?php

declare(strict_types=1);

namespace Waffle\Commons\Testing\Exception;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;

/**
 * A queue name the in-memory queue refuses because no driver accepts it: the queue's own failure (D-120, D-124), and
 * an invalid argument, as the Redis driver's own name exception is.
 */
final class InvalidQueueNameException extends InvalidArgumentException implements QueueExceptionInterface {}
