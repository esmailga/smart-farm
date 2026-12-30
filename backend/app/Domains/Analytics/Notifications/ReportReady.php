<?php

namespace App\Domains\Analytics\Notifications;

use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Analytics\Services\ReportBuilder;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Presenters\AnalyticsExport;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A scheduled report by email: worked out for each person, with only the figures they may see. */
class ReportReady extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(public readonly string $reportId) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $report = AnalyticsReport::query()->withoutGlobalScopes()->findOrFail($this->reportId);
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($report->farm_id);
        $organization = Organization::query()->findOrFail($report->organization_id);

        return $organization->run(fn () => $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable, $report, $farm) {
            $table = app(ReportBuilder::class)->build($farm, $notifiable, $report->name, $report->group_by, $report->measures, $report->filters);
            $benchmarks = app(PeerBenchmarks::class);
            $table = $benchmarks->appendToTable($table, $benchmarks->forReport($farm, $notifiable, $report->measures, $report->filters));

            return (new MailMessage)
                ->subject(__('notifications.report_ready.title', ['report' => $report->name, 'farm' => $farm->name]))
                ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
                ->line(__('notifications.report_ready.body', ['report' => $report->name, 'farm' => $farm->name]))
                ->action(__('notifications.report_ready.open'), route('farms.analytics', ['farm' => $farm->id, 'tab' => 'reports', 'report' => $report->id]))
                ->attachData(app(AnalyticsExport::class)->pdf($table, $farm), AnalyticsExport::filename($table, 'pdf'), ['mime' => 'application/pdf']);
        }));
    }
}
