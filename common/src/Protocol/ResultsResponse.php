<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The reply to a results call (§4.3). Lenient. */
final readonly class ResultsResponse implements Dto
{
    /**
     * @param list<int> $accepted
     * @param list<int> $duplicate
     * @param list<RejectedResult> $rejected
     */
    public function __construct(
        public array $accepted,
        public array $duplicate,
        public array $rejected,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'results_reply', ['accepted', 'duplicate', 'rejected'], strict: false);

        return new static($r->intList('accepted'), $r->intList('duplicate'), $r->dtoList('rejected', RejectedResult::class));
    }

    public function toArray(): array
    {
        return [
            'accepted' => $this->accepted,
            'duplicate' => $this->duplicate,
            'rejected' => array_map(fn(RejectedResult $j) => $j->toArray(), $this->rejected),
        ];
    }
}
