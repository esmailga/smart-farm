<?php

namespace App\Domains\Analytics\Services\Dashboard;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Tasks\Enums\TaskKind;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Tasks, plant health, treatments and plans waiting, counted on each farm's own calendar day. */
class WorkFigures
{
    /** Tasks are judged once their day has passed: those due in this many days before today. */
    public const TASK_DAYS = 30;

    /** Closed cases are looked at over this many days. */
    public const CASE_DAYS = 90;

    /**
     * @param  Collection<int, Farm>  $farms
     * @return array{open: int, late: int, days: int, due: int, on_time: int, done_late: int, not_done: int}
     */
    public function tasks(Collection $farms): array
    {
        return $this->countTasks($farms);
    }

    /**
     * Open cases and the living plants in them: the plants chosen for the case, or every plant of
     * the case's crop in its area. A plant in two cases counts once.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array{open: int, plants: int, severities: list<array{id: string, label: string, color: string, count: int}>}
     */
    public function health(Collection $farms): array
    {
        $open = DB::table('health_cases')->whereIn('farm_id', $farms->modelKeys())->whereNull('deleted_at')->where('status', '!=', 'closed')
            ->groupBy('severity')->selectRaw('severity, COUNT(*) AS cases')->pluck('cases', 'severity');
        $plants = DB::selectOne(<<<'SQL'
            WITH RECURSIVE cases AS (
                SELECT c.id, c.land_unit_id, c.crop_id, EXISTS (SELECT 1 FROM health_case_plants x WHERE x.health_case_id = c.id) AS chosen
                FROM health_cases c WHERE c.farm_id = ANY(:farms::uuid[]) AND c.deleted_at IS NULL AND c.status <> 'closed'
            ), areas AS (
                SELECT land_unit_id AS id, crop_id FROM cases WHERE NOT chosen AND land_unit_id IS NOT NULL
                UNION
                SELECT u.id, a.crop_id FROM land_units u JOIN areas a ON u.parent_id = a.id WHERE u.deleted_at IS NULL
            )
            SELECT COUNT(*) AS n FROM plants p
            WHERE p.farm_id = ANY(:farms2::uuid[]) AND p.deleted_at IS NULL AND p.status NOT IN ('dead', 'removed')
              AND (EXISTS (SELECT 1 FROM health_case_plants x JOIN cases c ON c.id = x.health_case_id WHERE x.plant_id = p.id)
                OR EXISTS (SELECT 1 FROM areas a WHERE a.id = p.land_unit_id AND (a.crop_id IS NULL OR a.crop_id = p.crop_id)))
            SQL, ['farms' => self::uuids($farms), 'farms2' => self::uuids($farms)])->n;

        return [
            'open' => (int) $open->sum(),
            'plants' => (int) $plants,
            'severities' => array_values(array_filter(array_map(fn (CaseSeverity $s) => [
                'id' => $s->value, 'label' => $s->getLabel(), 'color' => $s->hex(), 'count' => (int) ($open[$s->value] ?? 0),
            ], array_reverse(CaseSeverity::cases())), fn (array $s) => $s['count'] > 0)),
        ];
    }

    /**
     * Treatments of signed prescriptions not given yet, and how the cases closed lately ended.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array{due: int, late: int, days: int, closed: int, days_to_close: float|null, outcomes: list<array{id: string, label: string, count: int}>}
     */
    public function doctor(Collection $farms): array
    {
        $treatments = DB::table('prescription_applications as a')->join('prescriptions as p', 'p.id', '=', 'a.prescription_id')
            ->join('health_cases as c', 'c.id', '=', 'p.health_case_id')->join('farms as f', 'f.id', '=', 'c.farm_id')
            ->whereIn('c.farm_id', $farms->modelKeys())->whereNull('c.deleted_at')->where('p.status', 'signed')->where('a.status', 'pending')
            ->selectRaw('COUNT(*) FILTER (WHERE a.due_on < '.self::TODAY.') AS late', [self::now()])
            ->selectRaw('COUNT(*) FILTER (WHERE a.due_on BETWEEN '.self::TODAY.' AND '.self::TODAY.' + 7) AS due', [self::now(), self::now()])->first();
        $closed = DB::table('health_cases')->whereIn('farm_id', $farms->modelKeys())->whereNull('deleted_at')->where('status', 'closed')
            ->where('closed_at', '>=', now()->subDays(self::CASE_DAYS))->where('closed_at', '<=', now())
            ->groupBy('outcome')->selectRaw("COALESCE(outcome, 'other') AS outcome, COUNT(*) AS cases, SUM(EXTRACT(EPOCH FROM closed_at - opened_at)) / 86400 AS days")->get();
        $count = (int) $closed->sum('cases');

        return [
            'due' => (int) $treatments->due, 'late' => (int) $treatments->late,
            'days' => self::CASE_DAYS, 'closed' => $count,
            'days_to_close' => $count > 0 ? round((float) $closed->sum('days') / $count, 1) : null,
            'outcomes' => array_values(array_filter(array_map(fn (CaseOutcome $o) => [
                'id' => $o->value, 'label' => $o->getLabel(), 'count' => (int) $closed->where('outcome', $o->value)->sum('cases'),
            ], CaseOutcome::cases()), fn (array $o) => $o['count'] > 0)),
        ];
    }

    /**
     * Fertilization plans in use that wait for approval, and fertilizing and watering tasks.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array<string, mixed>
     */
    public function engineer(Collection $farms): array
    {
        return [
            'plans' => DB::table('fertilization_plans')->whereIn('farm_id', $farms->modelKeys())->whereNull('deleted_at')->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('approved_at')->orWhereNotNull('changed_after_approval_at'))->count(),
            'fertilizing' => $this->countTasks($farms, TaskKind::Fertilizer),
            'watering' => $this->countTasks($farms, TaskKind::Irrigation),
        ];
    }

    /** The day it is now on the farm of the row; takes the current time in UTC. */
    private const TODAY = "(?::timestamp AT TIME ZONE 'UTC' AT TIME ZONE f.timezone)::date";

    /**
     * @param  Collection<int, Farm>  $farms
     * @return array{open: int, late: int, days: int, due: int, on_time: int, done_late: int, not_done: int}
     */
    private function countTasks(Collection $farms, ?TaskKind $kind = null): array
    {
        $rows = DB::table('tasks as t')->join('farms as f', 'f.id', '=', 't.farm_id')
            ->whereIn('t.farm_id', $farms->modelKeys())->whereNull('t.deleted_at')->where('t.status', '!=', 'cancelled')
            ->when($kind, fn ($q) => $q->where('t.kind', $kind->value))
            ->selectRaw('t.status, t.due_on - '.self::TODAY.' AS days_left', [self::now()])
            ->selectRaw("(t.completed_at AT TIME ZONE 'UTC' AT TIME ZONE f.timezone)::date <= t.due_on AS in_time");
        $counts = DB::query()->fromSub($rows, 'r')
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'open') AS open")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'open' AND days_left < 0) AS late")
            ->selectRaw('COUNT(*) FILTER (WHERE days_left BETWEEN ? AND -1) AS due', [-self::TASK_DAYS])
            ->selectRaw("COUNT(*) FILTER (WHERE days_left BETWEEN ? AND -1 AND status = 'done' AND in_time) AS on_time", [-self::TASK_DAYS])
            ->selectRaw("COUNT(*) FILTER (WHERE days_left BETWEEN ? AND -1 AND status = 'open') AS not_done", [-self::TASK_DAYS])
            ->first();

        return [
            'open' => (int) $counts->open, 'late' => (int) $counts->late, 'days' => self::TASK_DAYS,
            'due' => (int) $counts->due, 'on_time' => (int) $counts->on_time, 'not_done' => (int) $counts->not_done,
            'done_late' => (int) $counts->due - (int) $counts->on_time - (int) $counts->not_done,
        ];
    }

    private static function now(): string
    {
        return now()->utc()->toDateTimeString();
    }

    /** @param Collection<int, Farm> $farms */
    private static function uuids(Collection $farms): string
    {
        return '{'.$farms->pluck('id')->implode(',').'}';
    }
}
