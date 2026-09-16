<?php

return [
    'length' => env('OTP_LENGTH', 4),
    'expires_minutes' => env('OTP_EXPIRES_MINUTES', 5),
    'default_otp' => env('OTP_DEFAULT_CODE', 1598),
    'default_otp_environments' => ['http://127.0.0.1:8000', 'https://naqi-ess-api.naqi.sa', 'https://naqi-ess-develop-api.naqi.sa'], // NEVER add 'production' here - see the double-guard in ResolvesDefaultOtp::matchesDefaultOtp()
];
