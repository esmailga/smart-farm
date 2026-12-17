<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\PlatformSetting;

/**
 * Billing settings the platform admin edits in the admin panel. Every value has a
 * default, so the platform works before anything is saved.
 */
class BillingSettings
{
    public const TRIAL_DAYS = 'billing.trial_days';

    public const TRIAL_PACKAGE = 'billing.trial_package_id';

    public const GRACE_DAYS = 'billing.grace_days';

    public const REMINDER_DAYS = 'billing.reminder_days';

    public const PAYMENT_INSTRUCTIONS = 'billing.payment_instructions';

    /** @var array<string, mixed> */
    private array $cache = [];

    public function trialDays(): int
    {
        return max(0, (int) $this->get(self::TRIAL_DAYS, 30));
    }

    public function graceDays(): int
    {
        return max(0, (int) $this->get(self::GRACE_DAYS, 7));
    }

    /** Days before the end date when owners are reminded, largest first. @return list<int> */
    public function reminderDays(): array
    {
        $days = array_map('intval', (array) $this->get(self::REMINDER_DAYS, [14, 7, 1]));
        $days = array_values(array_unique(array_filter($days, fn (int $d) => $d > 0)));
        rsort($days);

        return $days;
    }

    /** The package a free trial uses: the chosen one, else the first active package. */
    public function trialPackage(): ?Package
    {
        $id = $this->get(self::TRIAL_PACKAGE);

        return ($id ? Package::query()->where('is_active', true)->find($id) : null)
            ?? Package::query()->where('is_active', true)->orderBy('sort')->first();
    }

    /** @return array{ar: string, en: string} */
    public function paymentInstructions(): array
    {
        $value = (array) $this->get(self::PAYMENT_INSTRUCTIONS, []);

        return ['ar' => (string) ($value['ar'] ?? ''), 'en' => (string) ($value['en'] ?? '')];
    }

    /** The payment instructions in the given language, falling back to the other one. */
    public function paymentInstructionsIn(?string $locale = null): string
    {
        $all = $this->paymentInstructions();
        $locale ??= app()->getLocale();

        return $all[$locale] !== '' ? $all[$locale] : ($all[$locale === 'ar' ? 'en' : 'ar']);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return [
            'trial_days' => $this->trialDays(),
            'trial_package_id' => $this->trialPackage()?->id,
            'grace_days' => $this->graceDays(),
            'reminder_days' => $this->reminderDays(),
            'payment_instructions' => $this->paymentInstructions(),
        ];
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $map = [
            'trial_days' => self::TRIAL_DAYS,
            'trial_package_id' => self::TRIAL_PACKAGE,
            'grace_days' => self::GRACE_DAYS,
            'reminder_days' => self::REMINDER_DAYS,
            'payment_instructions' => self::PAYMENT_INSTRUCTIONS,
        ];
        foreach ($map as $field => $key) {
            if (array_key_exists($field, $values)) {
                $this->put($key, $values[$field]);
            }
        }
        activity('billing')->causedBy(auth()->user())->event('updated')
            ->withProperties(['attributes' => array_intersect_key($values, $map)])
            ->log('billing_settings_updated');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = PlatformSetting::query()->find($key)?->value;
        }

        return $this->cache[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        $this->cache[$key] = $value;
    }
}
