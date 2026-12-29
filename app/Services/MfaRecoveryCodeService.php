<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Single-use MFA recovery codes. Plaintext codes are returned exactly once at
 * generation; only bcrypt hashes are stored (encrypted at rest via the model
 * cast on users.mfa_recovery_codes).
 */
final class MfaRecoveryCodeService
{
    /** @return string[] plaintext codes to show the user once */
    public function generate(User $user, int $count = 8): array
    {
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < $count; $i++) {
            $code = Str::upper(Str::random(5)).'-'.Str::upper(Str::random(5));
            $codes[] = $code;
            $hashes[] = Hash::make($code);
        }
        $user->forceFill(['mfa_recovery_codes' => $hashes])->save();

        return $codes;
    }

    /** Consumes a recovery code if it matches an unused stored hash. */
    public function consume(User $user, string $code): bool
    {
        $code = Str::upper(trim($code));
        $hashes = is_array($user->mfa_recovery_codes) ? $user->mfa_recovery_codes : [];
        foreach ($hashes as $index => $hash) {
            if (is_string($hash) && Hash::check($code, $hash)) {
                unset($hashes[$index]);
                $user->forceFill(['mfa_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public function remaining(User $user): int
    {
        return is_array($user->mfa_recovery_codes) ? count($user->mfa_recovery_codes) : 0;
    }
}
