<?php
return [
    'payments_enabled'=>(bool)env('SCHOOL_PAYMENTS_ENABLED',false),
    // Staging never takes real money (see config/payments.php).
    'payments_live'=>env('APP_ENV')!=='staging' && (bool)env('SCHOOL_PAYMENTS_LIVE',false),
    'pending_payment_expiry_hours'=>(int)env('SCHOOL_PENDING_PAYMENT_EXPIRY_HOURS',24),
    'commission_percent'=>(int)env('SCHOOL_COMMISSION_PERCENT',10),
    'enrollment_fee_paisa'=>(int)env('SCHOOL_ENROLLMENT_FEE_PAISA',10000),
];
