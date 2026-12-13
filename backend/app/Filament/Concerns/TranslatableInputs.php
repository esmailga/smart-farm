<?php

namespace App\Filament\Concerns;

use App\Support\Localization\Locales;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

/**
 * One input per language for a translatable attribute, bound to "<attr>_translations.<locale>".
 * Arabic inputs are right-to-left, English inputs left-to-right, whatever the UI language.
 */
final class TranslatableInputs
{
    public static function make(string $attribute, bool $required = true, bool $textarea = false): Fieldset
    {
        $inputs = [];
        foreach (Locales::SUPPORTED as $code => $locale) {
            $input = ($textarea ? Textarea::make("{$attribute}_translations.{$code}") : TextInput::make("{$attribute}_translations.{$code}"))
                ->label($locale['name'])
                ->extraInputAttributes(['dir' => $locale['dir'], 'lang' => $code])
                ->required($required)
                ->maxLength($textarea ? 5000 : 255);
            $inputs[] = $input;
        }

        return Fieldset::make(__('fields.'.$attribute))->schema($inputs)->columns(2);
    }
}
