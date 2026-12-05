<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * `POST /api/agent/ack` (§4.3). Strict. `outcome` maps a command id to `done` or `failed: <why>`,
 * for ids among `command_ids`. Command ids start at 1, so the map always encodes as a JSON object.
 */
final readonly class AckRequest implements Dto
{
    /**
     * @param list<int> $commandIds
     * @param array<int, string> $outcome
     */
    public function __construct(
        public array $commandIds,
        public array $outcome,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $path ??= 'ack';
        $r = Reader::of($data, $path, ['command_ids', 'outcome'], strict: true);
        $ids = $r->intList('command_ids', min: 1);
        $outcome = [];
        foreach ($r->mapOf('outcome', fn(mixed $v, string $p) => Reader::checkString($v, $p, Patterns::OUTCOME), '/^[1-9]\d*$/D') as $id => $text) {
            if (!in_array((int) $id, $ids, true)) {
                throw new ProtocolException("{$path}.outcome.{$id}: not among command_ids");
            }
            $outcome[(int) $id] = $text;
        }

        return new static($ids, $outcome);
    }

    public function toArray(): array
    {
        return ['command_ids' => $this->commandIds, 'outcome' => $this->outcome];
    }
}
