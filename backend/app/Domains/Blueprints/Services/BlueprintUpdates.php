<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Lines\BlueprintLines;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Notifications\BlueprintChanged;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\Rootstock;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Offers changes of a blueprint to the clients that have their own copy. A client's copy is
 * never changed by the platform: the people who can edit it take or leave each line, and a
 * line nobody has decided stays waiting.
 */
class BlueprintUpdates
{
    public const TAKE = 'take';

    public const LEAVE = 'leave';

    /** Ties a client's new record to the blueprint it copies, if there is one. */
    public function linkRecord(Model $subject): ?BlueprintLink
    {
        $kind = BlueprintKind::of($subject);
        $source = match (true) {
            $kind === null || $subject->getAttribute('organization_id') === null => null,
            $subject instanceof CropCalendar => CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')
                ->where('crop_id', $subject->crop_id)->where('crop_variety_id', $subject->crop_variety_id)->oldest()->first(),
            in_array($kind, [BlueprintKind::Crop, BlueprintKind::Variety, BlueprintKind::Rootstock], true) => $subject->getAttribute('base_id')
                ? $kind->lines()->source($kind, $subject->getAttribute('base_id')) : null,
            default => null,
        };

        return $source ? $this->link($subject, $source) : null;
    }

    public function link(Model $subject, Model $source): BlueprintLink
    {
        $kind = BlueprintKind::of($subject);

        return BlueprintLink::query()->withoutGlobalScopes()->updateOrCreate(
            ['kind' => $kind, 'subject_id' => $subject->getKey()],
            [
                'organization_id' => $subject->getAttribute('organization_id'),
                'farm_id' => in_array($kind, [BlueprintKind::Calendar, BlueprintKind::Fertilization, BlueprintKind::Irrigation], true) ? $subject->getAttribute('farm_id') : null,
                'source_id' => $source->getKey(), 'base' => $kind->lines()->blueprint($source), 'pending_count' => 0, 'notified_hash' => null,
            ],
        );
    }

    /** A record that was removed, or is now about another crop, no longer follows its blueprint. */
    public function unlink(Model $record): void
    {
        $kind = BlueprintKind::of($record);
        BlueprintLink::query()->withoutGlobalScopes()->where('kind', $kind)
            ->where(fn ($q) => $q->where('subject_id', $record->getKey())->orWhere('source_id', $record->getKey()))->delete();
    }

    /** Links the copies clients made before blueprints existed. What differs today is left as it is. */
    public function linkExisting(): void
    {
        foreach ([Crop::class, CropVariety::class, Rootstock::class] as $model) {
            $model::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNotNull('base_id')->whereNotNull('organization_id')
                ->eachById(fn (Model $item) => $this->linkRecord($item));
        }
        CropCalendar::query()->withoutGlobalScopes()->whereNotNull('organization_id')->eachById(fn (Model $item) => $this->linkRecord($item));
    }

    /**
     * What the blueprint changed since the client last settled it, for the client to decide.
     *
     * @return list<Change>
     */
    public function changes(BlueprintLink $link, ?Model $subject = null): array
    {
        $subject ??= $link->subject();
        $source = $link->source();
        if ($subject === null || $source === null) {
            return [];
        }
        $lines = $link->kind->lines();
        $base = $link->base;
        $now = $lines->blueprint($source);
        $client = $lines->client($subject);

        $changes = [];
        foreach ($lines->groups($base, $now, $client) as $group => $keys) {
            $changed = array_filter($keys, fn (string $key) => BlueprintLines::normal($base[$key] ?? null) !== BlueprintLines::normal($now[$key] ?? null));
            $differs = array_filter($keys, fn (string $key) => ! $lines->same($key, $now[$key] ?? null, $client[$key] ?? null, $link));
            if ($changed === [] || $differs === []) {
                continue;
            }
            $values = array_combine($keys, array_map(fn (string $key) => $now[$key] ?? null, $keys));
            $changes[] = new Change(
                id: md5($group),
                token: md5((string) json_encode(BlueprintLines::normal($values))),
                label: $lines->groupLabel($group, $keys, $now + $base),
                before: $this->words($lines, $keys, $base),
                now: $this->words($lines, $keys, $now),
                yours: $this->words($lines, $keys, $client),
                values: $values,
            );
        }

        return $changes;
    }

    /**
     * Applies the client's decisions. A line whose blueprint changed again while the person was
     * deciding is not touched and stays waiting.
     *
     * @param  array<string, array{token: string, decision: string|null}>  $decisions  by change id
     * @return array{taken: int, left: int, waiting: int}
     */
    public function decide(BlueprintLink $link, array $decisions): array
    {
        return DB::transaction(function () use ($link, $decisions): array {
            $link = BlueprintLink::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($link->getKey());
            $subject = $link->subject();
            $lines = $link->kind->lines();
            $take = [];
            $settled = [];
            $counts = ['taken' => 0, 'left' => 0];

            foreach ($this->changes($link, $subject) as $change) {
                $decision = $decisions[$change->id] ?? null;
                if ($decision === null || $decision['token'] !== $change->token || ! in_array($decision['decision'], [self::TAKE, self::LEAVE], true)) {
                    continue;
                }
                if ($decision['decision'] === self::TAKE) {
                    $take += $change->values;
                }
                $settled += $change->values;
                $counts[$decision['decision'] === self::TAKE ? 'taken' : 'left']++;
            }

            if ($take !== [] && $subject !== null) {
                $lines->apply($subject, $link, $take);
            }
            $link->base = array_filter([...$link->base, ...$settled], fn (mixed $value) => $value !== null);
            $link->save();

            return [...$counts, 'waiting' => $this->refresh($link)];
        });
    }

    /** Recounts what is waiting; lines the client already has are settled without asking. */
    public function refresh(BlueprintLink $link): int
    {
        $subject = $link->subject();
        $source = $link->source();
        $changes = $this->changes($link, $subject);
        if ($subject !== null && $source !== null) {
            $waiting = array_merge([], ...array_map(fn (Change $change) => $change->values, $changes));
            $now = $link->kind->lines()->blueprint($source);
            $link->base = array_intersect_key($link->base, $waiting) + array_diff_key($now, $waiting);
        }
        $link->pending_count = count($changes);
        $link->saveQuietly();

        return $link->pending_count;
    }

    /** After the platform changed a blueprint: tell each client that has something new to decide. */
    public function announce(BlueprintKind $kind, string $sourceId): void
    {
        BlueprintLink::query()->withoutGlobalScopes()->where('kind', $kind)->where('source_id', $sourceId)->get()
            ->groupBy('organization_id')
            ->each(function (Collection $links, string $organizationId): void {
                $organization = Organization::query()->find($organizationId);
                if ($organization) {
                    $organization->run(fn () => $this->announceTo($organization, $links));
                }
            });
    }

    /** @param Collection<int, BlueprintLink> $links */
    private function announceTo(Organization $organization, Collection $links): void
    {
        $news = $links->filter(function (BlueprintLink $link): bool {
            if ($this->refresh($link) === 0) {
                $link->update(['notified_hash' => null]);

                return false;
            }
            $hash = md5(implode('|', array_map(fn (Change $change) => $change->id.$change->token, $this->changes($link))));
            $new = $hash !== $link->notified_hash;
            $link->update(['notified_hash' => $hash]);

            return $new;
        });
        if ($news->isEmpty()) {
            return;
        }

        foreach ($organization->users()->where('users.is_active', true)->get() as $user) {
            /** @var User $user */
            $mine = $news->filter(fn (BlueprintLink $link) => Gate::forUser($user)->allows('update', $link));
            if ($mine->isNotEmpty()) {
                $user->notify(new BlueprintChanged($organization->id, $mine->pluck('id')->values()->all()));
            }
        }
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $values
     */
    private function words(BlueprintLines $lines, array $keys, array $values): ?string
    {
        if (count($keys) === 1) {
            return $lines->text($keys[0], $values[$keys[0]] ?? null);
        }

        return collect($keys)->filter(fn (string $key) => isset($values[$key]))
            ->map(fn (string $key) => $lines->label($key, $values[$key]).': '.$lines->text($key, $values[$key]))->implode("\n") ?: null;
    }
}
