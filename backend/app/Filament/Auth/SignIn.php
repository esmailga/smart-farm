<?php

namespace App\Filament\Auth;

use App\Domains\Access\Services\AccessManager;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/** Sign-in page of every panel, with the look of the web app's. */
class SignIn extends Login
{
    protected static string $layout = 'filament.layouts.sign-in';

    private bool $workerOnlyRejected = false;

    public function hasLogo(): bool
    {
        return false;
    }

    /** Which panel this is, because the page around it is the same for all. */
    public function getSubheading(): string|Htmlable|null
    {
        return parent::getSubheading() ?? filament()->getBrandName();
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $this->workerOnlyRejected = false;

        if ($user instanceof User && $user->is_active && ! app(AccessManager::class)->canAccessWeb($user)) {
            $this->workerOnlyRejected = true;

            return false;
        }

        return parent::isUserAllowedToAccessPanel($user);
    }

    protected function throwFailureValidationException(): never
    {
        if ($this->workerOnlyRejected) {
            throw ValidationException::withMessages([
                'data.email' => __('auth.worker_mobile_only'),
            ]);
        }

        parent::throwFailureValidationException();
    }

    protected function getEmailFormComponent(): Component
    {
        $field = $this->withIcon(parent::getEmailFormComponent(), Heroicon::OutlinedEnvelope);

        return $field instanceof TextInput ? $field->autocomplete('username') : $field;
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
