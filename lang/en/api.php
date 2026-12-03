<?php

return [
    'dynamics_otp' => [
        'sent' => 'A verification code has been sent to your mobile number.',
        'resent' => 'A new verification code has been sent to your mobile number.',
        'no_mobile' => 'No mobile number is on file for this account, so an OTP cannot be sent.',
        'no_pending_login' => 'No pending Dynamics login found for this email. Please log in again.',
        'session_expired' => 'Your session has expired — please log in again with your password.',
        'send_failed' => 'Could not send the verification code: :error',
        'resend_failed' => 'Could not resend the verification code: :error',
        'invalid_or_expired' => 'Invalid or expired verification code.',
        'login_successful' => 'Login successful.',
        'sms_body' => 'Your Naqi ESS verification code is: :otp',
    ],
    'incentives' => [
        'session_invalid' => 'Your session is not recognised. Please log in again.',
        'no_personnel_number' => 'No personnel number is linked to this account, so incentives cannot be shown.',
        'record_not_found' => 'Incentive record not found.',
        'not_synced_yet' => 'Incentives data has not been synced yet. Please try again later.',
        'range_too_long' => 'The period cannot be longer than :max months.',
        'days_range_too_long' => 'The period cannot be longer than :max days.',
        'not_configured' => 'The Naqi incentives API key is not configured.',
        'sync_locked' => 'Another incentives sync is already running.',
        'sync_finished' => 'Incentives sync finished.',
    ],
];
