<?php

namespace App\Domains\Reports\Services;

use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Reports\Exceptions\ReportNotAvailableException;
use App\Domains\Reports\Models\ReportRun;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Runs a report for a farm: checks the farm's entitlements, validates parameters,
 * records the run (for caching and the audit trail) and returns the result.
 */
class ReportRunner
{
    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function run(string $key, Farm $farm, array $parameters = [], ?User $user = null): ReportRun
    {
        $report = $this->registry->make($key);

        if (! $this->entitlements->enabled($farm, $report->requiredFeature())) {
            throw ReportNotAvailableException::forFeature($report->requiredFeature());
        }

        $validated = Validator::make($parameters, $report->rules())->validate();
        ksort($validated);

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        $run = ReportRun::query()->create([
            'organization_id' => $organization->getKey(),
            'farm_id' => $farm->getKey(),
            'user_id' => $user?->getKey(),
            'report_key' => $key,
            'parameters' => $validated,
            'parameters_hash' => hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR)),
            'locale' => app()->getLocale(),
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $result = $report->run(new ReportContext($organization, $farm, $user, $validated, app()->getLocale()));
            $run->update(['status' => 'completed', 'result' => $result, 'finished_at' => now()]);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);

            throw $e;
        }

        return $run;
    }
}
