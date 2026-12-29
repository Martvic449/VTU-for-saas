<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePrivilegedMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) return $next($request);
        $privileged = $user->hasAnyRole(['super-admin', 'operations-admin', 'finance-admin', 'kyc-reviewer']);
        if (! $privileged && ! $user->mfa_confirmed_at) return $next($request);
        // The verified flag must belong to THIS user and be fresh (12 hours),
        // so a session verified as someone else, or before a promotion to a
        // privileged role, never satisfies the gate.
        $verifiedFor = (int) $request->session()->get('mfa_verified_user_id', 0);
        $verifiedAt = (int) $request->session()->get('mfa_verified_at', 0);
        $fresh = $verifiedAt > 0 && now()->timestamp - $verifiedAt <= 12 * 3600;
        if ($verifiedFor !== (int) $user->id || ! $fresh) {
            $request->session()->put('pending_mfa_user_id', $user->id);
            $request->session()->put('pending_mfa_at', now()->timestamp);
            return redirect()->route($user->mfa_confirmed_at ? 'mfa.challenge' : 'mfa.setup');
        }

        return $next($request);
    }
}
