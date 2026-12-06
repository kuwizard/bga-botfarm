<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Mysql\MysqlProbe;

/** Answers the set sequence, then `$default`, then `$live`. */
final class FakeProbe implements MysqlProbe
{
    /** @var list<bool> */
    public array $answers = [];
    public int $pings = 0;
    /** @var (\Closure(): bool)|null what answers once `answers` is used up and `default` is false */
    public ?\Closure $live = null;

    public function __construct(public bool $default = false)
    {
    }

    public function ping(): bool
    {
        $this->pings++;

        $answer = array_shift($this->answers);

        return $answer ?? ($this->default || ($this->live !== null && ($this->live)()));
    }
}
