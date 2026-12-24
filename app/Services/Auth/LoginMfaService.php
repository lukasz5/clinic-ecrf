<?php

namespace App\Services\Auth;

use App\Models\LoginMfaChallenge;
use App\Models\User;
use App\Notifications\LoginMfaCodeNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginMfaService
{
    public function issue(User $user, ?string $ip): LoginMfaChallenge
    {
        $code = (string) random_int(100000, 999999);
        $challenge = DB::transaction(function () use ($user, $ip, $code): LoginMfaChallenge {
            LoginMfaChallenge::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return LoginMfaChallenge::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'code_hash' => $this->hash($code),
                'expires_at' => now()->addMinutes(10),
                'request_ip' => $ip,
            ]);
        }, 3);

        $user->notifyNow(new LoginMfaCodeNotification($code));

        return $challenge;
    }

    public function verify(string $uuid, string $code, ?string $ip): User
    {
        $result = DB::transaction(function () use ($uuid, $code, $ip): array {
            $challenge = LoginMfaChallenge::query()->where('uuid', $uuid)->lockForUpdate()->first();
            if (! $challenge || $challenge->consumed_at !== null || $challenge->expires_at->isPast()) {
                return ['error' => 'Kod wygasł. Zaloguj się ponownie.'];
            }
            if ($challenge->attempts >= 5) {
                $challenge->update(['consumed_at' => now()]);

                return ['error' => 'Przekroczono liczbę prób. Zaloguj się ponownie.'];
            }

            $challenge->increment('attempts');
            if (! hash_equals($challenge->code_hash, $this->hash($code))) {
                if ($challenge->attempts >= 5) {
                    $challenge->update(['consumed_at' => now()]);
                }

                return ['error' => 'Nieprawidłowy kod jednorazowy.'];
            }
            if ($challenge->request_ip !== null && $ip !== null && ! hash_equals($challenge->request_ip, $ip)) {
                $challenge->update(['consumed_at' => now()]);

                return ['error' => 'Kontekst logowania uległ zmianie. Zaloguj się ponownie.'];
            }

            $challenge->update(['consumed_at' => now()]);
            $user = User::query()->with('tenant')->findOrFail($challenge->user_id);
            if ($user->status !== 'active' || $user->tenant?->status !== 'active') {
                return ['error' => 'Konto lub organizacja są nieaktywne.'];
            }
            $user->update(['last_login_at' => now()]);

            return ['user' => $user];
        }, 3);

        if (isset($result['error'])) {
            throw ValidationException::withMessages(['code' => $result['error']]);
        }

        return $result['user'];
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
