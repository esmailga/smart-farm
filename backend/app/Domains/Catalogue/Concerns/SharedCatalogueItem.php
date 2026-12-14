<?php

namespace App\Domains\Catalogue\Concerns;

use App\Domains\Tenancy\Exceptions\MissingOrganizationException;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalogue item that is either global (organization_id = null, curated by the
 * platform) or owned by one organization.
 *
 * Inside an organization (tenancy initialized) queries see the global items plus
 * the organization's own. An organization changes a global item by saving its own
 * copy with base_id = the global id (copy-on-write); visibleCatalogue() then shows
 * that copy instead of the global row. Records always refer to the root id
 * (base_id ?? id), so renaming or hiding never breaks history or reports.
 *
 * @property string|null $organization_id
 * @property string|null $base_id
 * @property bool $is_active
 *
 * @mixin Model
 */
trait SharedCatalogueItem
{
    public static function bootSharedCatalogueItem(): void
    {
        static::addGlobalScope('catalogue_visibility', function (Builder $builder): void {
            if (! tenancy()->initialized) {
                return;
            }
            $column = $builder->getModel()->qualifyColumn('organization_id');
            $builder->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, tenant()->getTenantKey()));
        });

        static::creating(function (Model $model): void {
            if (! $model->getAttribute('organization_id') && tenancy()->initialized) {
                $model->setAttribute('organization_id', tenant()->getTenantKey());
            }
            if ($model->getAttribute('base_id') && ! $model->getAttribute('organization_id')) {
                throw MissingOrganizationException::for($model);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('organization_id')) {
                throw MissingOrganizationException::cannotMove($model);
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<static, $this> */
    public function base(): BelongsTo
    {
        return $this->belongsTo(static::class, 'base_id');
    }

    public function isGlobal(): bool
    {
        return $this->organization_id === null;
    }

    public function isOverride(): bool
    {
        return $this->base_id !== null;
    }

    /** The id other records store: the global item for an override, else this item. */
    public function rootId(): string
    {
        return $this->base_id ?? $this->getKey();
    }

    /**
     * What one organization sees: its own items plus the global items it has not
     * overridden (hidden items included, filter with is_active when needed).
     */
    public function scopeVisibleCatalogue(Builder $query, ?string $organizationId = null): void
    {
        $organizationId ??= tenancy()->initialized ? tenant()->getTenantKey() : null;
        $table = $this->getTable();

        $query->withoutGlobalScope('catalogue_visibility');

        if ($organizationId === null) {
            $query->whereNull("{$table}.organization_id");

            return;
        }

        $query->where(function (Builder $q) use ($organizationId, $table): void {
            $q->where("{$table}.organization_id", $organizationId)
                ->orWhere(fn (Builder $global) => $global->whereNull("{$table}.organization_id")
                    ->whereNotExists(fn ($sub) => $sub->from("{$table} as overrides")
                        ->whereColumn('overrides.base_id', "{$table}.id")
                        ->where('overrides.organization_id', $organizationId)
                        ->whereNull('overrides.deleted_at')));
        });
    }

    /**
     * Copy a global item into the organization so it can be renamed or hidden there.
     * Returns the existing copy when there already is one.
     */
    public function customizeFor(string $organizationId): static
    {
        if (! $this->isGlobal()) {
            return $this;
        }

        $existing = static::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)->where('base_id', $this->getKey())
            ->whereNull('deleted_at')->first();
        if ($existing) {
            return $existing;
        }

        $copy = $this->replicate(['id', 'sync_version', 'created_at', 'updated_at', 'deleted_at']);
        $copy->setAttribute('organization_id', $organizationId);
        $copy->setAttribute('base_id', $this->getKey());
        $copy->save();

        return $copy;
    }
}
