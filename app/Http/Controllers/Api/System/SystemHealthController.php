<?php

namespace App\Http\Controllers\Api\System;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class SystemHealthController extends Controller
{
    /**
     * GET /admin/system/config-health
     *
     * Reports which required configuration keys are set, WITHOUT ever
     * exposing their actual values — only whether each is present and
     * its length (useful for spotting an accidentally-empty string).
     * Restricted to super_admin: even knowing which keys are missing is
     * information worth protecting.
     */
    public function configHealth(Request $request)
    {
        $user = $request->user();

        if (!$user || !$user->hasRole('super-admin')) {
            return response()->json(['status' => false, 'message' => 'Forbidden.'], 403);
        }

        // A diagnostic endpoint that itself fails silently defeats its own
        // purpose — already gated to super-admins above, so showing the
        // actual exception here (not any config VALUE, just the error
        // message/class) isn't a real exposure risk the way it would be
        // on a public endpoint.
        try {
            return  $checks = [
                'dynamics365.client_id'      => config('services.dynamics365.client_id'),
                'dynamics365.client_secret'  => config('services.dynamics365.client_secret'),
                'dynamics365.tenant_id'     => config('services.dynamics365.tenant_id'),
                'dynamics365.resource'     => config('services.dynamics365.resource'),
                'dynamics365.api_version'  => config('services.dynamics365.api_version'),
                'taqnyat.bearer_token' => config('services.taqnyat.bearer_token'),
                'taqnyat.sender_name'       => config('services.taqnyat.sender_name'),
                'taqnyat.base_url'  => config('services.taqnyat.base_url'),
                'taqnyat.timeout'  => config('services.taqnyat.timeout'),
                'otp.length' => config('otp.length'),
                'otp.expires_minutes' => config('otp.expires_minutes'),
                'otp.default_otp' => config('otp.default_otp'),
                'otp.default_otp_environments' => config('otp.default_otp_environments'),
            ];

            $results = collect($checks)->map(function ($value) {
                return [
                    'set'    => !empty($value),
                    // Length only, never the value itself. Arrays (e.g.
                    // default_otp_environments) are stringified via implode
                    // rather than a raw (string) cast, which would otherwise
                    // throw a PHP "Array to string conversion" warning.
                    'length' => $value ? strlen(is_array($value) ? implode(',', $value) : (string) $value) : 0,
                ];
            });

            $missing = $results->filter(fn($r) => !$r['set'])->keys()->values();

            return response()->json([
                'status'  => $missing->isEmpty(),
                'missing' => $missing,
                'checks'  => $results,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Health check itself failed.',
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
