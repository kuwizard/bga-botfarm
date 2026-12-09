<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The agent's state in a heartbeat (§4.3). */
enum AgentState: string
{
    case Idle = 'idle';
    case Working = 'working';
    case Draining = 'draining';
    case Updating = 'updating';
    case Preparing = 'preparing';
    case MemoryPaused = 'memory_paused';
    /** The goodbye: the agent's last heartbeat before it exits (§4.3); it carries `goodbye`. */
    case Stopping = 'stopping';
}
