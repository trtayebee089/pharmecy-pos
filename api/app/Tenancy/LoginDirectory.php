<?php

namespace App\Tenancy;

use App\Http\Controllers\Pos\CustomerController;
use App\Models\Central\TenantLogin;
use App\Models\Rider;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Platform-wide login directory (central `tenant_logins`): every staff phone/email
 * and every rider phone with app access points at exactly one pharmacy, so the
 * shared sign-in page knows where to look. Passwords never leave the pharmacy.
 */
class LoginDirectory
{
    public const CLASH = 'This phone/email is already registered on the platform; use another one.';

    /** Lower-cased email, or an 11-digit 01XXXXXXXXX phone; null for anything else. */
    public function normalize(string $login): ?string
    {
        $login = trim($login);
        if (str_contains($login, '@')) {
            $email = mb_strtolower($login);

            return str_ends_with($email, '@users.invalid') ? null : $email;
        }

        return CustomerController::normalizePhone($login);
    }

    public function find(string $login): ?TenantLogin
    {
        $normalized = $this->normalize($login);

        return $normalized ? TenantLogin::where('login', $normalized)->first() : null;
    }

    /** Throws a validation error (on the `email` or `phone` field) when another subject already owns a login. */
    public function assertAvailable(User|Rider $subject): void
    {
        $tenant = tenant();
        if (! $tenant) {
            return;
        }
        foreach ($this->loginsOf($subject) as $field => $login) {
            $owner = TenantLogin::where('login', $login)->first();
            $mine = $owner && $owner->tenant_id === $tenant->id && $owner->kind === $this->kind($subject) && $owner->subject_id === $subject->getKey();
            if ($owner && ! $mine) {
                throw ValidationException::withMessages([$field => self::CLASH]);
            }
        }
    }

    /**
     * Makes the directory hold exactly this subject's current logins. Updated in place in one
     * central transaction: a login never disappears in between, and a clash on the unique
     * login rolls the whole change back, leaving the previous rows.
     */
    public function sync(User|Rider $subject): void
    {
        $tenant = tenant();
        if (! $tenant) {
            return;
        }
        $owner = ['tenant_id' => $tenant->id, 'kind' => $this->kind($subject), 'subject_id' => $subject->getKey()];
        $logins = array_values($this->loginsOf($subject));
        $active = $this->isActive($subject);

        DB::connection('central')->transaction(function () use ($owner, $logins, $active) {
            TenantLogin::where($owner)->when($logins, fn ($q) => $q->whereNotIn('login', $logins))->delete();
            foreach ($logins as $login) {
                $row = TenantLogin::where($owner)->where('login', $login)->first();
                $row ? $row->update(['active' => $active]) : TenantLogin::create($owner + ['login' => $login, 'active' => $active]);
            }
        });
    }

    public function forget(User|Rider $subject): void
    {
        if ($tenant = tenant()) {
            TenantLogin::where(['tenant_id' => $tenant->id, 'kind' => $this->kind($subject), 'subject_id' => $subject->getKey()])->delete();
        }
    }

    /** @return array<string, string> field => normalized login */
    private function loginsOf(User|Rider $subject): array
    {
        if ($subject instanceof Rider) {
            $phone = $subject->password ? $this->normalize((string) $subject->phone) : null;

            return array_filter(['phone' => $phone]);
        }

        return array_filter([
            'email' => $subject->email ? $this->normalize((string) $subject->email) : null,
            'phone' => $subject->phone ? $this->normalize((string) $subject->phone) : null,
        ]);
    }

    private function kind(Model $subject): string
    {
        return $subject instanceof Rider ? 'rider' : 'staff';
    }

    private function isActive(User|Rider $subject): bool
    {
        // An attribute not set on the model takes the column default: status 'active', is_active true.
        return $subject instanceof Rider
            ? ($subject->status ?? 'active') === 'active'
            : (bool) ($subject->is_active ?? true);
    }
}
