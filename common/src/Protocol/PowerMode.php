<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** How a client goes off until a time (§4.3, H6): the client setting `power_off`, and the command's `mode`. */
enum PowerMode: string
{
    /** Switched off; its clock starts it (`rtcwake -m off`). */
    case Off = 'off';

    /** Asleep; its clock wakes it. For a computer whose clock can't start it from off (`msi`). */
    case Sleep = 'sleep';
}
