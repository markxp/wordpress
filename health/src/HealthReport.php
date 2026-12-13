<?php

declare(strict_types=1);

namespace Health;

final readonly class HealthReport
{
    /**
     * @param list<CheckResult> $results
     */
    public function __construct(
        public array $results,
    ) {
    }

    public function isPassing(): bool
    {
        foreach ($this->results as $result) {
            if ($result->isUnhealthy()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<CheckResult>
     */
    public function unhealthyResults(): array
    {
        $unhealthy = [];
        foreach ($this->results as $result) {
            if ($result->isUnhealthy()) {
                $unhealthy[] = $result;
            }
        }

        return $unhealthy;
    }

    /**
     * @return array{
     *     passing: bool,
     *     checks: list<array{
     *         name: string,
     *         status: string,
     *         reason: string|null,
     *         metrics: array<string, int|float|string|bool|null>
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'passing' => $this->isPassing(),
            'checks' => array_map(
                static fn (CheckResult $result): array => $result->toArray(),
                $this->results,
            ),
        ];
    }
}
