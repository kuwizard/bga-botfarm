<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

/** A client's connection status (§4.3, "Client status"); see {@see ClientStatus}. */
enum ClientState: string
{
    /** Last heard from under 15 s ago. */
    case Online = 'online';
    /** 15–60 s, or longer during the server's first 2 min (D-BF-11). */
    case Lagging = 'lagging';
    /** Over 60 s while the server has been up for over 2 min. */
    case Lost = 'lost';
    /** Lost for over 30 min, or said goodbye on shutdown. */
    case Offline = 'offline';
    /** Switched off or asleep on purpose (H6), until its clock starts it. */
    case Off = 'off';
}
