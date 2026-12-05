<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A body that doesn't match the contract (PROTOCOL.md). The message starts with the path of the
 * bad field (`heartbeat.metrics.cpu_pct: expected a number, got "12%"`).
 */
final class ProtocolException extends \InvalidArgumentException
{
}
