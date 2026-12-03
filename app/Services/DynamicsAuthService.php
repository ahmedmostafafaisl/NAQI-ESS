<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

use App\Models\DynamicsUser;
use App\Repositories\Contracts\DynamicsUserRepositoryInterface;
use App\Repositories\Contracts\SettingRepositoryInterface;
use App\Services\Concerns\ResolvesDefaultOtp;

class DynamicsAuthService
{
    use ResolvesDefaultOtp;

    /** Setting key toggling whether the OTP SMS is actually sent. Disabled (i.e. SMS IS sent) by default if the setting doesn't exist yet. */
    protected const SKIP_SEND_OTP_SETTING_KEY = 'skip_send_dynamics_otp';

    public function __construct(
        protected Dynamics365Service $dynamics,
        protected TaqnyatService $taqnyat,
        protected DynamicsUserRepositoryInterface $dynamicsUsers,
        protected FirestoreService $firestore,
        protected SettingRepositoryInterface $settings,
    ) {}


    public function login(string $email, string $password, ?string $deviceToken, ?string $lang, ?string $appVersion, ?string $devicePlatform, ?string $resource = null, ?string $deviceId = null): array
    {
        $result = $this->dynamics->loginUser(
            email: $email,
            password: $password,
            deviceToken: $deviceToken ?? '',
            lang: $lang,
            appVersion: $appVersion ?? '',
            devicePlatform: $devicePlatform ?? '',
            resource: $resource,
        );

        if (! $result['success']) {
            return $this->failure('dynamics_rejected', $result['error']);
        }

        $session = $this->sessionAttributes($result);

        if (empty($result['mobile'])) {
            $fallback = $this->completeLoginWithFixedOtp($email, $password, $deviceToken, $deviceId, $result['raw'], $session);

            // No configured fallback for this case — genuinely can't do
            // anything for this account, same failure as before.
            return $fallback ?? $this->failure('no_mobile');
        }

        $otp = $this->generateOtp();
        $otpExpiresAt = now()->addMinutes((int) config('otp.expires_minutes', 5));

        $attributes = [
            'password' => $password,
            'mobile' => $result['mobile'],
            'otp' => $otp,
            'otp_expires_at' => $otpExpiresAt,
        ] + $session;

        if ($deviceToken) {
            $attributes['device_token'] = $deviceToken;
        }

        if ($deviceId) {
            $attributes['device_id'] = $deviceId;
        }

        $this->dynamicsUsers->updateOrCreate($email, $attributes);

        if ($deviceId) {
            $this->firestore->saveDeviceRecord($email, $deviceId);
        }

        // Cache the RAW Dynamics envelope so verifyOtp() below can format it
        // through the exact same DynamicsLoginResource this method's caller
        // uses — one source of truth for the response shape, not two.
        cache()->put("dynamics_pending_login:{$email}", $result['raw'], $otpExpiresAt);

        if ($this->skipSendOtpEnabled()) {
            return ['success' => true, 'error_code' => null, 'error' => null, 'raw' => $result['raw']];
        }

        $sms = $this->taqnyat->sendOtp($result['mobile'], $otp, $this->resolveLocale($lang));

        if (! $sms['success']) {
            // Same underlying problem as an empty mobile: this account
            // can't receive a real Saudi SMS (e.g. a non-Saudi number like
            // a UAE +971 number, which Taqnyat can't reach) — same fixed-
            // code fallback applies. Only for this specific error_code,
            // though: an actual Taqnyat outage or bad credentials
            // (taqnyat_rejected/request_failed) is a real operational
            // problem that should still surface as an error, not be
            // silently papered over.
            if ($sms['error_code'] === 'invalid_mobile') {
                $fallback = $this->completeLoginWithFixedOtp($email, $password, $deviceToken, $deviceId, $result['raw'], $session);

                if ($fallback) {
                    return $fallback;
                }
            }

            return [
                'success' => false,
                'error_code' => 'send_failed',
                'error' => $sms['error'],
                'raw' => $sms['raw'],
            ];
        }

        return ['success' => true, 'error_code' => null, 'error' => null, 'raw' => $result['raw']];
    }

    /**
     * @return array{success:bool, error_code:?string, error:?string, raw:?array}
     */
    public function verifyOtp(string $email, string $otp): array
    {
        $dynamicsUser = $this->dynamicsUsers->findByEmail($email);

        $isRealOtp = $dynamicsUser
            && $dynamicsUser->otp === $otp
            && $dynamicsUser->otp_expires_at
            && ! $dynamicsUser->otp_expires_at->isPast();

        // The default/testing OTP bypasses expiry entirely — always
        // available for QA/app-store review, not just within whatever
        // window happens to be left on a real code. Still requires an
        // actual pending Dynamics session to exist below, though — it
        // only skips the SMS-code check.
        //
        // Deliberately relies ONLY on matchesDefaultOtp() — that method is
        // the single source of truth for the environment gate + timing-safe
        // comparison. Adding `|| $otp === config('otp.default_otp', 1598)`
        // here bypasses both of those guards and reintroduces a hardcoded
        // "1598" fallback even when OTP_DEFAULT_CODE is unset. Don't.
        $isDefaultOtp = $this->matchesDefaultOtp($otp);

        // Independent of what's actually stored on $dynamicsUser->otp —
        // completeLoginWithFixedOtp() already saves this same value there
        // during login(), so $isRealOtp above would normally catch it too,
        // but checking it directly here means it still works even if that
        // record's otp field ever gets out of sync (a resend, a race, a
        // manual edit) — same standalone guarantee OTP_DEFAULT_CODE
        // already gets via matchesDefaultOtp(), just for the empty/invalid
        // mobile fallback code instead.
        $isEmptyMobileOtp = $this->matchesEmptyMobileDefaultOtp($otp);

        // Outcome only — never log the submitted OTP itself, even at debug
        // level. It's a live verification code (or a bypass code, if
        // that's configured), not something that belongs in a log file.
        Log::debug('DynamicsAuthService::verifyOtp', [
            'email' => $email,
            'has_pending_dynamics_user' => (bool) $dynamicsUser,
            'is_real_otp' => $isRealOtp,
            'is_default_otp' => $isDefaultOtp,
            'is_empty_mobile_otp' => $isEmptyMobileOtp,
        ]);

        if (! $dynamicsUser || (! $isRealOtp && ! $isDefaultOtp && ! $isEmptyMobileOtp)) {
            return $this->failure('invalid_otp');
        }

        $pending = cache()->get("dynamics_pending_login:{$email}");

        if (! $pending) {
            return $this->failure('session_expired');
        }

        $dynamicsUser->forceFill(['otp' => null, 'otp_expires_at' => null])->save();
        cache()->forget("dynamics_pending_login:{$email}");

        return ['success' => true, 'error_code' => null, 'error' => null, 'raw' => $pending];
    }

    /**
     * @return array{success:bool, error_code:?string, error:?string, mobile:?string}
     */
    public function resendOtp(string $email, ?string $lang): array
    {
        $dynamicsUser = $this->dynamicsUsers->findByEmail($email);

        if (! $dynamicsUser || ! $dynamicsUser->mobile) {
            return $this->failure('no_pending_login');
        }

        $pending = cache()->get("dynamics_pending_login:{$email}");

        if (! $pending) {
            return $this->failure('session_expired');
        }

        $otp = $this->generateOtp();
        $otpExpiresAt = now()->addMinutes((int) config('otp.expires_minutes', 5));

        $dynamicsUser->forceFill(['otp' => $otp, 'otp_expires_at' => $otpExpiresAt])->save();

        // Extend the cached session so it still lines up with the new OTP's expiry.
        cache()->put("dynamics_pending_login:{$email}", $pending, $otpExpiresAt);

        if ($this->skipSendOtpEnabled()) {
            return ['success' => true, 'error_code' => null, 'error' => null, 'mobile' => $dynamicsUser->mobile];
        }

        $sms = $this->taqnyat->sendOtp($dynamicsUser->mobile, $otp, $this->resolveLocale($lang));

        if (! $sms['success']) {
            return $this->failure('resend_failed', $sms['error']);
        }

        return ['success' => true, 'error_code' => null, 'error' => null, 'mobile' => $dynamicsUser->mobile];
    }

    public function maskMobile(string $mobile): string
    {
        $digits = preg_replace('/\D/', '', $mobile);
        $tail = substr($digits, -2);

        return str_repeat('*', max(0, strlen($digits) - 2)) . $tail;
    }

    protected function failure(string $code, ?string $detail = null): array
    {
        return ['success' => false, 'error_code' => $code, 'error' => $detail, 'raw' => null];
    }

    /**
     * Whether the OTP SMS should actually be sent — a real Setting
     * (admin-manageable, no deploy needed), not a config value, same
     * pattern as AuthService::notifyOldDevicesEnabled(). Defaults to
     * "yes, send it" if the setting doesn't exist yet — skipping delivery
     * is something that has to be turned on deliberately, not a silent
     * default.
     *
     * When enabled, the OTP/session/cache all still get created exactly as
     * normal — only the actual Taqnyat API call is skipped. This is meant
     * to pair with OTP_DEFAULT_CODE: with both set, the entire
     * login -> verify cycle completes without ever touching Taqnyat.
     */
    /**
     * Shared by two call sites: an account with no mobile on file, and an
     * account whose mobile Taqnyat can't reach (non-Saudi number). Both
     * boil down to "we cannot deliver a real OTP here" — the fix is the
     * same fixed/known code standing in as this account's OTP, saved
     * exactly like a real one so verifyOtp()'s existing matching logic
     * needs no special-casing.
     *
     * Returns null (meaning: no fallback configured, caller should return
     * its own real failure) if OTP_EMPTY_MOBILE_DEFAULT_CODE isn't set.
     */
    /**
     * Whether $submittedOtp matches OTP_EMPTY_MOBILE_DEFAULT_CODE directly
     * — not gated by environment (see config/otp.php's reasoning: an
     * account with no reachable mobile can't get a real code in
     * production either, so restricting this to non-production would
     * just permanently lock it out there).
     */
    protected function matchesEmptyMobileDefaultOtp(string $submittedOtp): bool
    {
        $fixedOtp = config('otp.empty_mobile_default_otp');

        if (empty($fixedOtp)) {
            return false;
        }

        return hash_equals((string) $fixedOtp, $submittedOtp);
    }

    /**
     * Identity recorded at every successful Dynamics login, used by the
     * local-DB endpoints (incentives) to scope data to this employee:
     * personnel_number = Data.Worker; the session token is stored only as
     * a sha256 hash. A new login replaces it (latest session wins).
     */
    public static function sessionAttributes(array $loginResult): array
    {
        $attributes = ['dynamics_session_at' => now()];

        if (! empty($loginResult['worker'])) {
            $attributes['personnel_number'] = mb_strtoupper(trim((string) $loginResult['worker']));
        }

        if (! empty($loginResult['token'])) {
            $attributes['dynamics_token_hash'] = hash('sha256', (string) $loginResult['token']);
        }

        return $attributes;
    }

    protected function completeLoginWithFixedOtp(string $email, string $password, ?string $deviceToken, ?string $deviceId, array $raw, array $session = []): ?array
    {
        $fixedOtp = config('otp.empty_mobile_default_otp');

        if (empty($fixedOtp)) {
            return null;
        }

        $otpExpiresAt = now()->addMinutes((int) config('otp.expires_minutes', 5));

        $attributes = [
            'password' => $password,
            'otp' => (string) $fixedOtp,
            'otp_expires_at' => $otpExpiresAt,
        ] + $session;

        if ($deviceToken) {
            $attributes['device_token'] = $deviceToken;
        }

        if ($deviceId) {
            $attributes['device_id'] = $deviceId;
        }

        $this->dynamicsUsers->updateOrCreate($email, $attributes);

        if ($deviceId) {
            $this->firestore->saveDeviceRecord($email, $deviceId);
        }

        cache()->put("dynamics_pending_login:{$email}", $raw, $otpExpiresAt);

        // Reports success via the exact same shape a real SMS send would
        // return — no separate message needed, the caller's normal "sent"
        // message applies here too since, from the client's perspective,
        // the login step completed the same way.
        return ['success' => true, 'error_code' => null, 'error' => null, 'raw' => $raw];
    }

    protected function skipSendOtpEnabled(): bool
    {
        $setting = $this->settings->findByKey(self::SKIP_SEND_OTP_SETTING_KEY);

        return $setting ? (bool) $setting->cast_value : false;
    }

    protected function generateOtp(): string
    {
        return (string) random_int(
            (int) str_pad('1', (int) config('otp.length', 4), '0'),
            (int) str_pad('9', (int) config('otp.length', 4), '9')
        );
    }

    protected function resolveLocale(?string $lang): string
    {
        return str_starts_with(strtolower((string) $lang), 'ar') ? 'ar' : 'en';
    }
}
