<?php

namespace App\Domains\Blueprints\Services;

/** One line of a blueprint that changed, as the client sees it. */
final readonly class Change
{
    /** @param array<string, mixed> $values the blueprint's values to copy, null for a removed line */
    public function __construct(
        public string $id,
        public string $token,
        public string $label,
        public ?string $before,
        public ?string $now,
        public ?string $yours,
        public array $values,
    ) {}
}
