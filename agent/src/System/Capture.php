<?php

declare(strict_types=1);

namespace Botfarm\Agent\System;

/** A command started in the background, polled from the agent's loop (nothing blocks on it). */
interface Capture
{
    public function finished(): bool;

    /** The standard output once {@see finished()}; null when the command failed. */
    public function output(): ?string;
}
