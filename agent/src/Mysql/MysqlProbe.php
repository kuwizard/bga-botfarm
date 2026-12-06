<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

/** "Does a MySQL answer on 127.0.0.1:3307 as root/root?" The tests fake it; {@see MysqliProbe} is the real one. */
interface MysqlProbe
{
    public function ping(): bool;
}
