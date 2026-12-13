<?php

namespace App\Domains\Reports\Services;

use App\Domains\Reports\Contracts\Report;
use InvalidArgumentException;

class ReportRegistry
{
    /** @var array<string, class-string<Report>> */
    private array $reports = [];

    /** @param class-string<Report> $class */
    public function register(string $class): void
    {
        $key = $class::key();

        if (isset($this->reports[$key]) && $this->reports[$key] !== $class) {
            throw new InvalidArgumentException("Report key [{$key}] is already registered.");
        }

        $this->reports[$key] = $class;
    }

    public function make(string $key): Report
    {
        $class = $this->reports[$key] ?? throw new InvalidArgumentException("Unknown report [{$key}].");

        return app($class);
    }

    /** @return array<string, class-string<Report>> */
    public function all(): array
    {
        return $this->reports;
    }
}
