<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** `POST /api/agent/enroll` (§4.3). Strict. */
final readonly class EnrollRequest implements Dto
{
    /** @param list<string> $phpExtensions */
    public function __construct(
        public string $enrollToken,
        public string $name,
        public ?string $location,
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
        public string $agentVersion,
        /** F4, as in {@see ClientInfo} */
        public ?string $user = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'enroll', [
            'enroll_token', 'name', 'location', 'hostname', 'os', 'arch', 'wsl', 'cpus', 'threads',
            'mem_total_mb', 'php_version', 'php_extensions', 'mysql_version', 'agent_version', 'user',
        ], strict: true);

        return new static(
            $r->string('enroll_token'),
            $r->string('name', Patterns::NAME),
            $r->stringOrNull('location'),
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
            $r->string('agent_version'),
            $r->stringOrNull('user', optional: true),
        );
    }

    public function toArray(): array
    {
        return [
            'enroll_token' => $this->enrollToken,
            'name' => $this->name,
            'location' => $this->location,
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
            'agent_version' => $this->agentVersion,
        ] + ($this->user === null ? [] : ['user' => $this->user]);
    }
}
