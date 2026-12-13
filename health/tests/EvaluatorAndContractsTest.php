<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\CheckInterface;
use Health\CheckResult;
use Health\CheckStatus;
use Health\HealthEvaluator;
use Health\HealthReport;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;
use stdClass;

class EvaluatorAndContractsTest extends TestCase
{
    public function testCheckResultHelpersAndToArray(): void
    {
        $healthy = CheckResult::healthy('temp', 'ok', ['count' => 1]);
        $skipped = CheckResult::skipped('cgroup', 'not linux');
        $unhealthy = CheckResult::unhealthy('mem', 'oom risk', ['ratio' => 0.95]);

        $this->assertSame(CheckStatus::Healthy, $healthy->status);
        $this->assertTrue($healthy->isPassing());
        $this->assertFalse($healthy->isUnhealthy());

        $this->assertSame(CheckStatus::Skipped, $skipped->status);
        $this->assertTrue($skipped->isPassing());
        $this->assertFalse($skipped->isUnhealthy());

        $this->assertSame(CheckStatus::Unhealthy, $unhealthy->status);
        $this->assertFalse($unhealthy->isPassing());
        $this->assertTrue($unhealthy->isUnhealthy());

        $this->assertSame([
            'name' => 'mem',
            'status' => 'unhealthy',
            'reason' => 'oom risk',
            'metrics' => ['ratio' => 0.95],
        ], $unhealthy->toArray());
    }

    public function testEvaluatorPassesWhenChecksAreHealthyOrSkipped(): void
    {
        $checkA = new class () implements CheckInterface {
            public function check(): CheckResult
            {
                return CheckResult::healthy('a');
            }
        };
        $checkB = new class () implements CheckInterface {
            public function check(): CheckResult
            {
                return CheckResult::skipped('b', 'skipped on macOS');
            }
        };

        $report = (new HealthEvaluator([$checkA, $checkB]))->evaluate();

        $this->assertInstanceOf(HealthReport::class, $report);
        $this->assertTrue($report->isPassing());
        $this->assertSame([], $report->unhealthyResults());
        $this->assertCount(2, $report->toArray()['checks']);
        $this->assertTrue($report->toArray()['passing']);
    }

    public function testEvaluatorFailsWhenAnyCheckIsUnhealthy(): void
    {
        $healthy = new class () implements CheckInterface {
            public function check(): CheckResult
            {
                return CheckResult::healthy('a');
            }
        };
        $failing = new class () implements CheckInterface {
            public function check(): CheckResult
            {
                return CheckResult::unhealthy('b', 'saturated');
            }
        };

        $report = (new HealthEvaluator([$healthy, $failing]))->evaluate();

        $this->assertFalse($report->isPassing());
        $unhealthy = $report->unhealthyResults();
        $this->assertCount(1, $unhealthy);
        $this->assertSame('b', $unhealthy[0]->name);
        $this->assertFalse($report->toArray()['passing']);
    }

    public function testEvaluatorRejectsNonCheckInterfaceItems(): void
    {
        $this->expectException(InvalidCheckConfigException::class);

        new HealthEvaluator([new stdClass()]);
    }
}
