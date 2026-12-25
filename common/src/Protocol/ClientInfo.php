<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A heartbeat's `info` (§4.3): the computer as {@see EnrollRequest} describes it, reported again at
 * each agent start, because the scheduler matches `requires` against it (§4.5) and PHP or MySQL may
 * have been installed or upgraded since. Strict.
 */
final readonly class ClientInfo implements Dto
{
    public const string POWER_READY = 'ready';

    /** @param list<string> $phpExtensions */
    public function __construct(
        public string $hostname,
        public string $os,
        public string $arch,
        public bool $wsl,
        public int $cpus,
        public int $threads,
        public int $memTotalMb,
        public string $phpVersion,
        public array $phpExtensions,
        public ?string $mysqlVersion,
        /** F4: who the agent runs as, for the client page's `ssh` command; left out when unknown */
        public ?string $user = null,
        /** H6: {@see POWER_READY}, or why it can't go off until a time; left out when the installer didn't allow it */
        public ?string $power = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'info', [
            'hostname', 'os', 'arch', 'wsl', 'cpus', 'threads', 'mem_total_mb', 'php_version', 'php_extensions', 'mysql_version', 'user', 'power',
        ], strict: true);

        return new static(
            $r->string('hostname'),
            $r->string('os'),
            $r->string('arch'),
            $r->bool('wsl'),
            $r->int('cpus', min: 1),
            $r->int('threads', min: 1),
            $r->int('mem_total_mb', min: 0),
            $r->string('php_version'),
            $r->stringList('php_extensions'),
            $r->stringOrNull('mysql_version'),
            $r->stringOrNull('user', optional: true),
            $r->stringOrNull('power', optional: true),
        );
    }

    public function toArray(): array
    {
        return [
            'hostname' => $this->hostname,
            'os' => $this->os,
            'arch' => $this->arch,
            'wsl' => $this->wsl,
            'cpus' => $this->cpus,
            'threads' => $this->threads,
            'mem_total_mb' => $this->memTotalMb,
            'php_version' => $this->phpVersion,
            'php_extensions' => $this->phpExtensions,
            'mysql_version' => $this->mysqlVersion,
        ] + ($this->user === null ? [] : ['user' => $this->user])
            + ($this->power === null ? [] : ['power' => $this->power]);
    }
}
