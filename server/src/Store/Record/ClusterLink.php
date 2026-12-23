<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Common\Json;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\StoreException;

/** One of `clusters.links`: `{"kind": "commit|bug|cluster", "ref": "…"}`. */
final readonly class ClusterLink
{
    public function __construct(public LinkKind $kind, public string $ref)
    {
    }

    public static function fromJson(mixed $json): self
    {
        $kind = is_array($json) && is_string($json['kind'] ?? null) ? LinkKind::tryFrom($json['kind']) : null;
        $ref = is_array($json) ? $json['ref'] ?? null : null;
        if ($kind === null || !is_string($ref)) {
            throw new StoreException('clusters.links: not a link: ' . Json::encode($json, 'link'));
        }

        return new self($kind, $ref);
    }

    /** `bug:1234`, as `farm cluster link` takes it. */
    public function key(): string
    {
        return "{$this->kind->value}:{$this->ref}";
    }

    /** @return array{kind: string, ref: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'ref' => $this->ref];
    }
}
