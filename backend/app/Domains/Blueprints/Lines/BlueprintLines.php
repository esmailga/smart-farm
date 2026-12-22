<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Catalogue\Models\GrowthStage;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads a blueprint and a client's copy of it as the same set of lines (key => value), so
 * they can be compared, shown and copied one line at a time. A value is null when that side
 * does not have the line.
 */
abstract class BlueprintLines
{
    /** @var array<string, string> */
    private array $stages = [];

    /** The client's record, or null when it has been removed. */
    public function subject(BlueprintKind $kind, string $id): ?Model
    {
        return $this->find($kind->model(), $id);
    }

    /** The platform's record, or null when it has been removed. */
    public function source(BlueprintKind $kind, string $id): ?Model
    {
        return $this->find($kind->model(), $id);
    }

    /** @return array<string, mixed> */
    abstract public function blueprint(Model $source): array;

    /** @return array<string, mixed> lines from the blueprint under its keys, the client's own ones under "own:" */
    abstract public function client(Model $subject): array;

    /**
     * Copies lines of the blueprint to the client's record. A null value removes the line.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $sections  where the lines apply, for plans that have an amount per section
     */
    abstract public function apply(Model $subject, BlueprintLink $link, array $values, array $sections = []): void;

    abstract public function label(string $key, mixed $value): string;

    /** The value in words, or null when there is none. */
    abstract public function text(string $key, mixed $value): ?string;

    /** Whether the client's line already says what the blueprint says. */
    public function same(string $key, mixed $blueprint, mixed $client, ?BlueprintLink $link = null): bool
    {
        return self::normal($blueprint) === self::normal($client);
    }

    /**
     * Lines that only make sense together are decided together.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $client
     * @return array<string, list<string>> group => keys
     */
    public function groups(array $base, array $now, array $client): array
    {
        $keys = array_keys($now + $base);

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $values
     */
    public function groupLabel(string $group, array $keys, array $values): string
    {
        return $this->label($group, $values[$group] ?? null);
    }

    /** Comparable form: values read back from JSON may have their keys in another order. */
    public static function normal(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_filter(array_map(self::normal(...), $value), fn (mixed $v) => $v !== null);
            ksort($value);

            return $value === [] ? null : $value;
        }

        return $value === '' ? null : $value;
    }

    /** One language of a text stored as {"ar": ..., "en": ...}. */
    public static function translated(mixed $value, ?string $locale = null): ?string
    {
        if (! is_array($value)) {
            return $value === null || $value === '' ? null : (string) $value;
        }

        return $value[$locale ?? app()->getLocale()] ?? (array_values(array_filter($value))[0] ?? null);
    }

    /** A decimal without trailing zeros, so 2.500000 and 2.5 are the same value. */
    public static function number(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string) $value;

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    protected function stage(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return $this->stages[$id.app()->getLocale()] ??= (function () use ($id): string {
            $stage = GrowthStage::query()->withoutGlobalScopes()->find($id);

            return $stage ? "{$stage->bbch_code} · {$stage->name}" : __('blueprints.stage_removed');
        })();
    }

    /**
     * Parts of a line, separated by dots. A part written in the other direction (an Arabic
     * product on an English page) is isolated, so it does not reorder what is around it.
     *
     * @param  array<int, string|null>  $parts
     */
    protected static function join(array $parts, string $separator = ' · '): string
    {
        $arabic = app()->getLocale() === 'ar';
        $isolate = fn (string $part): string => preg_match($arabic ? '/[A-Za-z]/' : '/\p{Arabic}/u', $part) ? "\u{2068}{$part}\u{2069}" : $part;

        return implode($separator, array_map($isolate, array_filter($parts, fn (?string $part) => $part !== null && $part !== '')));
    }

    /** @param class-string<Model> $model */
    protected function find(string $model, string $id): ?Model
    {
        $query = $model::query()->withoutGlobalScopes()->whereKey($id);
        if (method_exists($model, 'bootSoftDeletes')) {
            $query->whereNull('deleted_at');
        }

        return $query->first();
    }
}
