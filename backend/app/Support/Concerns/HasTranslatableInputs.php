<?php

namespace App\Support\Concerns;

use Spatie\Translatable\HasTranslations;

/**
 * Exposes each translatable attribute (spatie/laravel-translatable) as a virtual
 * "<attribute>_translations" array, e.g. name_translations = ['ar' => ..., 'en' => ...].
 *
 * Forms bind one input per language to "name_translations.ar" / "name_translations.en",
 * so both languages are always edited side by side.
 */
trait HasTranslatableInputs
{
    use HasTranslations {
        setAttribute as private translationsSetAttribute;
    }

    public function getAttribute($key)
    {
        if (is_string($key) && ($base = $this->translatableBase($key)) !== null) {
            return $this->getTranslations($base);
        }

        return parent::getAttribute($key);
    }

    public function setAttribute($key, $value)
    {
        if (is_string($key) && ($base = $this->translatableBase($key)) !== null) {
            $this->setTranslations($base, array_filter((array) $value, fn ($v) => $v !== null && $v !== ''));

            return $this;
        }

        return $this->translationsSetAttribute($key, $value);
    }

    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($this->getTranslatableAttributes() as $base) {
            $attributes[$base.'_translations'] = $this->getTranslations($base);
        }

        return $attributes;
    }

    private function translatableBase(string $key): ?string
    {
        if (! str_ends_with($key, '_translations')) {
            return null;
        }

        $base = substr($key, 0, -strlen('_translations'));

        return in_array($base, $this->getTranslatableAttributes(), true) ? $base : null;
    }
}
