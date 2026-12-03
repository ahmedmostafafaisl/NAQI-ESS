<?php

namespace App\Services;

use App\Models\DynamicsUser;
use App\Repositories\Contracts\DynamicsUserRepositoryInterface;

/**
 * Verifies an app caller (email + Dynamics session token) against what was
 * recorded at their last successful dynamics-login / home-page login.
 *
 * Needed because the incentives endpoints read OUR database, not Dynamics —
 * Dynamics never sees these requests, so it can't validate the token for us.
 * Constant-time comparison of sha256 hashes; the raw token is never stored.
 */
class DynamicsSessionService
{
    public function __construct(protected DynamicsUserRepositoryInterface $dynamicsUsers) {}

    /** @return array{user:?DynamicsUser, error_code:?string} */
    public function resolve(string $email, string $token): array
    {
        $user = $this->dynamicsUsers->findByEmail($email);

        if (! $user || ! $user->dynamics_token_hash
            || ! hash_equals($user->dynamics_token_hash, hash('sha256', $token))) {
            return ['user' => null, 'error_code' => 'session_invalid'];
        }

        if (! $user->personnel_number) {
            return ['user' => null, 'error_code' => 'no_personnel_number'];
        }

        return ['user' => $user, 'error_code' => null];
    }
}
