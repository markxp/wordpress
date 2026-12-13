<?php

declare(strict_types=1);

namespace Health;

final readonly class HealthEvaluator
{
    /** @var list<CheckInterface> */
    private array $checks;

    /**
     * @param iterable<mixed> $checks
     */
    public function __construct(iterable $checks)
    {
        $validated = [];
        foreach ($checks as $check) {
            if (!$check instanceof CheckInterface) {
                throw new InvalidCheckConfigException(
                    sprintf('Every check must implement %s.', CheckInterface::class),
                );
            }
            $validated[] = $check;
        }

        $this->checks = $validated;
    }

    public function evaluate(): HealthReport
    {
        $results = [];
        foreach ($this->checks as $check) {
            $results[] = $check->check();
        }

        return new HealthReport($results);
    }
}
