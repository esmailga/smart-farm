<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** Sign-in page of every panel, with the look of the web app's. */
class SignIn extends Login
{
    protected static string $layout = 'filament.layouts.sign-in';

    public function hasLogo(): bool
    {
        return false;
    }

    /** Which panel this is, because the page around it is the same for all. */
    public function getSubheading(): string|Htmlable|null
    {
        return parent::getSubheading() ?? filament()->getBrandName();
    }

    protected function getEmailFormComponent(): Component
    {
        return $this->withIcon(parent::getEmailFormComponent(), Heroicon::OutlinedEnvelope);
    }

    protected function getPasswordFormComponent(): Component
    {
        return $this->withIcon(parent::getPasswordFormComponent(), Heroicon::OutlinedLockClosed);
    }

    private function withIcon(Component $field, Heroicon $icon): Component
    {
        return $field instanceof TextInput ? $field->prefixIcon($icon, isInline: true) : $field;
    }
}
