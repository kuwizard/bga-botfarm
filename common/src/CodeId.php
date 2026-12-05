<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * The code a game ran on: `<commit10>` or `<commit10>+<8 hex>` (PLAN.md D-BF-10). A seed replays
 * the same game only on the same code.
 *
 * The 8 hex digits are the start of the snapshot's tree hash (`git write-tree` on a temporary
 * index), present when the working tree differs from HEAD. That includes untracked new files:
 * the game repos' older `git diff HEAD` hash missed them although they were shipped.
 */
final readonly class CodeId implements \Stringable
{
    private const string PATTERN = '/^([0-9a-f]{10})(?:\+([0-9a-f]{8}))?$/D';

    private function __construct(
        /** The first 10 hex digits of the commit */
        public string $commit,
        /** The first 8 hex digits of the snapshot's tree, null when the code is a clean commit */
        public ?string $tree,
    ) {
    }

    /** @throws \InvalidArgumentException */
    public static function parse(string $code): self
    {
        if (preg_match(self::PATTERN, $code, $m) !== 1) {
            throw new \InvalidArgumentException("Not a code id like a1b2c3d4e5 or a1b2c3d4e5+0f9e8d7c: \"{$code}\"");
        }

        return new self($m[1], ($m[2] ?? '') === '' ? null : $m[2]);
    }

    public static function isValid(string $code): bool
    {
        return preg_match(self::PATTERN, $code) === 1;
    }

    /**
     * From full hashes. `$treeSha` is the snapshot's tree when it differs from HEAD's, null for a
     * clean commit.
     *
     * @throws \InvalidArgumentException when a hash is shorter than needed or not lowercase hex
     */
    public static function of(string $commitSha, ?string $treeSha = null): self
    {
        if (preg_match('/^[0-9a-f]{10,}$/D', $commitSha) !== 1) {
            throw new \InvalidArgumentException("Not a commit hash: \"{$commitSha}\"");
        }
        if ($treeSha !== null && preg_match('/^[0-9a-f]{8,}$/D', $treeSha) !== 1) {
            throw new \InvalidArgumentException("Not a tree hash: \"{$treeSha}\"");
        }

        return new self(substr($commitSha, 0, 10), $treeSha === null ? null : substr($treeSha, 0, 8));
    }

    public function isClean(): bool
    {
        return $this->tree === null;
    }

    public function toString(): string
    {
        return $this->tree === null ? $this->commit : "{$this->commit}+{$this->tree}";
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
