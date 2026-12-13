<?php

namespace App\Support\Concerns;

/**
 * Enum labels come from lang/{locale}/enums.php, so every case must be translated
 * in both Arabic and English (enforced by tests).
 */
trait TranslatableEnum
{
    abstract public static function translationKey(): string;

    public function getLabel(): string
    {
        return __(static::translationKey().'.'.$this->value);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->getLabel();
        }

        return $options;
    }
}
