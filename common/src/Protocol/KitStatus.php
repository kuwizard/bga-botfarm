<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A game's status as the kit writes it (§4.2): it played to the end or failed. */
enum KitStatus: string
{
    case Pass = 'pass';
    case Fail = 'fail';
}
