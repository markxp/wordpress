<?php

declare(strict_types=1);

namespace Health;

enum CheckStatus: string
{
    case Healthy = 'healthy';
    case Unhealthy = 'unhealthy';
    case Skipped = 'skipped';
}
