<?php

namespace App\Domains\Reports\Exceptions;

use App\Domains\Billing\Enums\FeatureCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReportNotAvailableException extends HttpException
{
    public static function forFeature(FeatureCode $feature): self
    {
        return new self(403, __('reports.errors.not_in_package', ['feature' => $feature->value]));
    }
}
