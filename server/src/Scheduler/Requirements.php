<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

/**
 * A manifest's `requires` (§4.1), checked against what the agent reported at enroll and on each
 * start (§4.5 step 1): PHP version, PHP extensions, MySQL major version.
 *
 * A version constraint is `>=8.4`, `>8.4`, `<=8.4`, `<8.4`, `=8.4`, `==8.4` or `!=8.4`, compared
 * with `version_compare`; a bare `8.4` means "8.4 or any 8.4.x" (that is how `mysql: "8.4"`
 * reads: the major version).
 */
final readonly class Requirements
{
    private const string CONSTRAINT = '/^\s*(>=|<=|>|<|==|=|!=)?\s*(\d+(?:\.\d+)*)\s*$/D';

    /** @param list<string> $extensions */
    public function __construct(
        public ?string $php = null,
        public array $extensions = [],
        public ?string $mysql = null,
    ) {
    }

    /**
     * @param array<string, mixed> $info `clients.info` (§4.3 enroll body)
     * @return ?string why the client can't play the project; null when it can
     */
    public function unmetBy(array $info): ?string
    {
        if ($this->php !== null) {
            $version = $info['php_version'] ?? null;
            if (!is_string($version) || !self::satisfies($version, $this->php)) {
                return 'PHP ' . (is_string($version) ? $version : 'unknown') . " does not meet {$this->php}";
            }
        }
        $have = $info['php_extensions'] ?? [];
        $have = is_array($have) ? array_map(static fn(mixed $e): string => strtolower(is_string($e) ? $e : ''), $have) : [];
        $missing = array_values(array_filter($this->extensions, static fn(string $e): bool => !in_array(strtolower($e), $have, true)));
        if ($missing !== []) {
            return 'missing PHP extensions: ' . implode(', ', $missing);
        }
        if ($this->mysql !== null) {
            $version = $info['mysql_version'] ?? null;
            if (!is_string($version) || !self::satisfies($version, $this->mysql)) {
                return 'MySQL ' . (is_string($version) ? $version : 'none') . " does not meet {$this->mysql}";
            }
        }

        return null;
    }

    /** Whether `$version` (`8.4.14`, `8.4.4-0ubuntu1`) meets `$constraint`. Unreadable = no. */
    public static function satisfies(string $version, string $constraint): bool
    {
        if (preg_match(self::CONSTRAINT, $constraint, $c) !== 1 || preg_match('/^\d+(?:\.\d+)*/', $version, $v) !== 1) {
            return false;
        }
        [$op, $want, $have] = [$c[1], $c[2], $v[0]];
        if ($op === '') {
            return $have === $want || str_starts_with($have, "{$want}.");
        }

        return version_compare($have, $want, $op === '=' ? '==' : $op);
    }
}
