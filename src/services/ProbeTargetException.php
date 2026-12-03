<?php

declare(strict_types=1);

namespace johnfmorton\llmready\services;

/**
 * A URL the cache probe refuses to request. The message is safe to show the
 * user.
 */
class ProbeTargetException extends \RuntimeException
{
}
