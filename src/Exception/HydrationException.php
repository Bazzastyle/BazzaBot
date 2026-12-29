<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Exception;

/**
 * Thrown when a Telegram payload cannot be turned into one of the Types objects:
 * the payload is not an object, a required field is missing, or a field has an
 * unexpected type.
 */
class HydrationException extends BazzabotException
{
}
