<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A command for the agent, riding back on the heartbeat reply (§4.3). */
enum CommandKind: string
{
    case CancelJobs = 'cancel_jobs';
    case Drain = 'drain';
    case Undrain = 'undrain';
    case UpdateAgent = 'update_agent';
    case RestartAgent = 'restart_agent';
    case FlushSpool = 'flush_spool';
    case PurgeWorkspace = 'purge_workspace';
    case RestartMysql = 'restart_mysql';
    case PowerOff = 'power_off';
    case CollectDiagnostics = 'collect_diagnostics';
}
