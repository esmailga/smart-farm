<?php

namespace App\Domains\Reports\Contracts;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Reports\Services\ReportContext;

/**
 * A report definition. Reports live in code, declare the feature that unlocks them,
 * validate their parameters, and return plain data (rendered by the web app,
 * Filament widgets or exporters).
 */
abstract class Report
{
    /** Unique, stable key, e.g. "farm.overview". */
    abstract public static function key(): string;

    /** Feature that must be enabled for the farm. */
    abstract public function requiredFeature(): FeatureCode;

    /** @return array<string, mixed> Laravel validation rules for the parameters. */
    abstract public function rules(): array;

    /** @return array<string, mixed> */
    abstract public function run(ReportContext $context): array;

    /** Translated title (lang/{locale}/reports.php). */
    public function title(): string
    {
        return __('reports.'.static::key().'.title');
    }

    public function description(): string
    {
        return __('reports.'.static::key().'.description');
    }
}
