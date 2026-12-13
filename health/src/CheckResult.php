<?php

declare(strict_types=1);

namespace Health;

final readonly class CheckResult
{
    /**
     * @param array<string, int|float|string|bool|null> $metrics
     */
    public function __construct(
        public string $name,
        public CheckStatus $status,
        public ?string $reason = null,
        public array $metrics = [],
    ) {
    }

    /**
     * @param array<string, int|float|string|bool|null> $metrics
     */
    public static function healthy(string $name, ?string $reason = null, array $metrics = []): self
    {
        return new self($name, CheckStatus::Healthy, $reason, $metrics);
    }

    /**
     * @param array<string, int|float|string|bool|null> $metrics
     */
    public static function unhealthy(string $name, string $reason, array $metrics = []): self
    {
        return new self($name, CheckStatus::Unhealthy, $reason, $metrics);
    }

    /**
     * @param array<string, int|float|string|bool|null> $metrics
     */
    public static function skipped(string $name, string $reason, array $metrics = []): self
    {
        return new self($name, CheckStatus::Skipped, $reason, $metrics);
    }

    public function isPassing(): bool
    {
        return $this->status !== CheckStatus::Unhealthy;
    }

    public function isUnhealthy(): bool
    {
        return $this->status === CheckStatus::Unhealthy;
    }

    /**
     * @return array{
     *     name: string,
     *     status: string,
     *     reason: string|null,
     *     metrics: array<string, int|float|string|bool|null>
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'status' => $this->status->value,
            'reason' => $this->reason,
            'metrics' => $this->metrics,
        ];
    }
}
