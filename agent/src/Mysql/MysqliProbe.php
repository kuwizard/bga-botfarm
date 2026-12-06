<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

/**
 * What the harnesses do: a `mysqli` connect to 127.0.0.1:3307 as root/root. A short timeout, so a
 * MySQL that hangs (rather than refuses) doesn't stall the agent's loop for long.
 */
final class MysqliProbe implements MysqlProbe
{
    public function __construct(
        private readonly string $host = MysqlManager::HOST,
        private readonly int $port = MysqlManager::PORT,
        private readonly int $timeoutS = 2,
    ) {
    }

    public function ping(): bool
    {
        try {
            $db = mysqli_init();
            if ($db === false) {
                return false; // @codeCoverageIgnore
            }
            $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, $this->timeoutS);
            $db->real_connect($this->host, 'root', 'root', null, $this->port);
            $db->close();

            return true;
        } catch (\mysqli_sql_exception) {
            return false;
        }
    }
}
