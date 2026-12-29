<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Accounting\WalletProvisioningService;
use App\Services\AuditLogger;
use App\Services\MfaRecoveryCodeService;
use App\Services\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WebAuthController
{
    private const PRIVILEGED_ROLES = ['super-admin', 'operations-admin', 'finance-admin', 'kyc-reviewer'];

    public function showLogin() { return view('auth.login'); }
    public function showRegister() { return view('auth.register'); }

    public function register(Request $request, WalletProvisioningService $wallets): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
        ]);
        $data['email'] = strtolower(trim($data['email']));
        $user = DB::transaction(function () use ($data, $wallets): User {
            $user = User::create($data);
            $user->assignRole('customer');
            $wallets->create('user', (int) $user->id);
            return $user;
        });
        Auth::login($user);
        $request->session()->regenerate();
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);
        }
        return redirect()->route('verification.notice');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string', 'max:128']]);
        $email = strtolower(trim($data['email']));
        $key = 'web-login:'.$email.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) throw ValidationException::withMessages(['email' => 'Too many sign-in attempts. Try again in a minute.']);
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user || ! Hash::check($data['password'], $user->password) || $user->status !== 'active') {
            RateLimiter::hit($key, 60);
            if ($user && $user->status === 'active') {
                $failures = min(255, (int) $user->failed_login_attempts + 1);
                $user->forceFill(['failed_login_attempts' => $failures, 'locked_until' => $failures >= 10 ? now()->addMinutes(15) : $user->locked_until])->save();
            }
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }
        if ($user->locked_until && $user->locked_until->isFuture()) throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        RateLimiter::clear($key);

        // MFA gate applies to privileged roles (mandatory) and to any other
        // user who has enabled MFA. It runs before email-verification login
        // so an unverified privileged account is never fully authenticated
        // on password alone.
        $privileged = $user->hasAnyRole(self::PRIVILEGED_ROLES);
        if ($privileged || $user->mfa_confirmed_at) {
            $request->session()->regenerate();
            $request->session()->put('pending_mfa_user_id', $user->id);
            $request->session()->put('pending_mfa_at', now()->timestamp);
            return $user->mfa_confirmed_at ? redirect()->route('mfa.challenge') : redirect()->route('mfa.setup');
        }

        if (! $user->hasVerifiedEmail()) {
            Auth::login($user);
            $request->session()->regenerate();
            $this->sendVerificationThrottled($user);
            return redirect()->route('verification.notice');
        }

        $user->forceFill(['last_login_at' => now(), 'failed_login_attempts' => 0, 'locked_until' => null])->save();
        Auth::login($user);
        $request->session()->regenerate();
        app(AuditLogger::class)->record('auth.login', null, 'user', (string) $user->id, null, ['channel' => 'web'], (int) $user->id);
        $tenant = $request->attributes->get('tenant');
        if ($user->hasRole('tenant-owner')) {
            return $tenant
                ? redirect()->route('tenant.dashboard')
                : redirect()->route('reseller.dashboard');
        }
        if ($tenant) {
            if (DB::table('tenant_customers')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->where('status', 'active')->exists()) return redirect()->route('tenant.customer.dashboard');
            return redirect()->route('home');
        }
        $hasDirectWallet = DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $user->id)->whereNull('tenant_id')->exists();
        if (! $hasDirectWallet) {
            $customerDomain = DB::table('tenant_customers')->join('tenants', 'tenants.id', '=', 'tenant_customers.tenant_id')
                ->join('tenant_domains', 'tenant_domains.tenant_id', '=', 'tenants.id')->where('tenant_customers.user_id', $user->id)
                ->where('tenant_customers.status', 'active')->where('tenants.status', 'active')->whereNotNull('tenant_domains.verified_at')
                ->where('tenant_domains.tls_status', 'active')
                ->orderByDesc('tenant_customers.created_at')->select('tenant_domains.hostname')->first();
            if ($customerDomain) return redirect()->away('https://'.$customerDomain->hostname.'/customer/dashboard');
        }
        return redirect()->route('dashboard');
    }

    public function showChallenge(Request $request)
    {
        abort_unless($this->pendingMfaUser($request), 403);
        return view('auth.mfa-challenge');
    }

    public function challenge(Request $request, TotpService $totp, MfaRecoveryCodeService $recovery): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $this->pendingMfaUser($request);
        abort_unless($user, 403);
        $mfaKey = 'mfa-challenge:'.$user->id;
        if (RateLimiter::tooManyAttempts($mfaKey, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many authenticator attempts. Try again in a few minutes.']);
        }
        $code = trim($data['code']);
        $valid = false;
        if (preg_match('/^\d{6}$/', $code)) {
            $counter = $totp->verifyWithCounter((string) $user->mfa_secret_encrypted, $code);
            // Reject replay of a code from an already-used time step.
            if ($counter !== null && ($user->mfa_last_counter === null || $counter > (int) $user->mfa_last_counter)) {
                $user->forceFill(['mfa_last_counter' => $counter])->save();
                $valid = true;
            }
        } elseif ($recovery->consume($user, $code)) {
            $valid = true;
            app(AuditLogger::class)->record('auth.mfa.recovery_code_used', null, 'user', (string) $user->id, null, ['remaining' => $recovery->remaining($user)], (int) $user->id);
        }
        if (! $user->mfa_confirmed_at || ! $valid) {
            RateLimiter::hit($mfaKey, 300);
            throw ValidationException::withMessages(['code' => 'The authenticator code is invalid.']);
        }
        RateLimiter::clear($mfaKey);
        return $this->completeMfaLogin($request, $user);
    }

    public function showSetup(Request $request, TotpService $totp)
    {
        $user = $this->pendingMfaUser($request) ?: $request->user();
        abort_unless($user && $user->status === 'active' && $user->hasAnyRole(self::PRIVILEGED_ROLES), 403);
        // A confirmed MFA secret is NEVER displayed again. Anyone holding only
        // the password must go through the challenge, not read the secret.
        if ($user->mfa_confirmed_at) {
            return redirect()->route('mfa.challenge');
        }
        // Always generate a fresh secret for an unconfirmed enrollment so a
        // previously displayed (possibly observed) secret is never reused.
        $secret = $totp->generateSecret();
        $user->forceFill(['mfa_secret_encrypted' => $secret, 'mfa_last_counter' => null])->save();
        return view('auth.mfa-setup', ['secret' => $secret, 'uri' => $totp->uri($secret, $user->email, config('app.name'))]);
    }

    public function confirmSetup(Request $request, TotpService $totp, MfaRecoveryCodeService $recovery): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $this->pendingMfaUser($request) ?: $request->user();
        abort_unless($user && $user->status === 'active' && $user->hasAnyRole(self::PRIVILEGED_ROLES), 403);
        abort_if($user->mfa_confirmed_at, 409, 'MFA is already enabled.');
        $mfaKey = 'mfa-setup:'.$user->id;
        if (RateLimiter::tooManyAttempts($mfaKey, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many authenticator attempts. Try again in a few minutes.']);
        }
        $counter = $user->mfa_secret_encrypted ? $totp->verifyWithCounter((string) $user->mfa_secret_encrypted, $data['code']) : null;
        if ($counter === null) {
            RateLimiter::hit($mfaKey, 300);
            throw ValidationException::withMessages(['code' => 'The authenticator code is invalid.']);
        }
        RateLimiter::clear($mfaKey);
        $user->forceFill(['mfa_confirmed_at' => now(), 'mfa_last_counter' => $counter])->save();
        $codes = $recovery->generate($user);
        app(AuditLogger::class)->record('auth.mfa.enabled', null, 'user', (string) $user->id, null, ['channel' => 'web'], (int) $user->id);
        $response = $this->completeMfaLogin($request, $user);
        return $response->with('mfa_recovery_codes', $codes)
            ->with('status', 'Multi-factor authentication enabled. Save your recovery codes now; they are shown only once.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    /** Pending-MFA user, enforcing a 10-minute expiry on the pending state. */
    private function pendingMfaUser(Request $request): ?User
    {
        $userId = $request->session()->get('pending_mfa_user_id');
        $pendingAt = (int) $request->session()->get('pending_mfa_at', 0);
        if (! $userId || $pendingAt === 0 || now()->timestamp - $pendingAt > 600) {
            $request->session()->forget(['pending_mfa_user_id', 'pending_mfa_at']);
            return null;
        }
        $user = User::find((int) $userId);
        if (! $user || $user->status !== 'active') {
            $request->session()->forget(['pending_mfa_user_id', 'pending_mfa_at']);
            return null;
        }
        return $user;
    }

    private function completeMfaLogin(Request $request, User $user): RedirectResponse
    {
        $user->forceFill(['last_login_at' => now(), 'failed_login_attempts' => 0, 'locked_until' => null])->save();
        Auth::login($user);
        $request->session()->forget(['pending_mfa_user_id', 'pending_mfa_at']);
        $request->session()->regenerate();
        $request->session()->put('mfa_verified', true);
        $request->session()->put('mfa_verified_user_id', $user->id);
        $request->session()->put('mfa_verified_at', now()->timestamp);
        app(AuditLogger::class)->record('auth.login', null, 'user', (string) $user->id, null, ['channel' => 'web', 'mfa' => true], (int) $user->id);
        if (! $user->hasVerifiedEmail()) {
            $this->sendVerificationThrottled($user);
            return redirect()->route('verification.notice');
        }
        return redirect()->route('dashboard');
    }

    private function sendVerificationThrottled(User $user): void
    {
        $key = 'verification-mail:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 3)) return;
        RateLimiter::hit($key, 3600);
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
