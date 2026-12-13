<?php

declare(strict_types=1);

namespace Health;

interface CheckInterface
{
    public function check(): CheckResult;
}
