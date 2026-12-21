<?php

declare(strict_types=1);

namespace Botfarm\Agent\Update;

/** Why a release can't be used; the message goes into the `update_failed` event. */
final class UpdateException extends \RuntimeException
{
}
