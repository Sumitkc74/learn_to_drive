<?php
// Manual payment receiving details. Real values come from Render; when
// none of the three is set, clearly-marked demo test accounts are shown
// instead so the flow can be tried end to end. Setting any one of them
// in Render switches the page to the real values automatically — demo
// test accounts are never mixed in with real ones.
$manualEsewaId = env('MANUAL_PAYMENT_ESEWA_ID');
$manualKhaltiId = env('MANUAL_PAYMENT_KHALTI_ID');
$manualBankDetails = env('MANUAL_PAYMENT_BANK_DETAILS');
$isStaging = env('APP_ENV') === 'staging';
// Staging never takes real money: gateway live mode and real manual
// receiving details are forced off even if copied from production env.
$manualDemo = $isStaging || ! ($manualEsewaId || $manualKhaltiId || $manualBankDetails);
return [
    'enabled'=>(bool)env('PREMIUM_PAYMENTS_ENABLED',false),
    'live'=>!$isStaging && (bool)env('PREMIUM_PAYMENTS_LIVE',false),
    'amount_paisa'=>(int)env('PREMIUM_PRICE_PAISA',0),
    'days'=>(int)env('PREMIUM_ACCESS_DAYS',0),
    // Lifetime Premium: a one-time payment that never expires. When true,
    // access_days on the payment record is stored as 0 (meaning lifetime)
    // and premium_until is set 100 years out — there is no separate
    // lifetime column, and hasPremium() already only checks isFuture().
    'lifetime'=>(bool)env('PREMIUM_LIFETIME',false),
    // Accounts whose payments never count as revenue (owner's own
    // account is a plain User, so role checks miss it). Comma-separated.
    'revenue_excluded_emails'=>array_values(array_filter(array_map(fn($e)=>strtolower(trim($e)), explode(',', (string)env('REVENUE_EXCLUDED_EMAILS','sumitkc74@gmail.com'))))),
    'pending_manual_expiry_days'=>(int)env('PREMIUM_PENDING_MANUAL_EXPIRY_DAYS',7),
    'pending_gateway_expiry_hours'=>(int)env('PREMIUM_PENDING_GATEWAY_EXPIRY_HOURS',24),
    'khalti_key'=>env('KHALTI_SECRET_KEY'),
    'esewa_code'=>env('ESEWA_PRODUCT_CODE'),
    'esewa_secret'=>env('ESEWA_SECRET_KEY'),
    // Manual payment: the learner pays by bank transfer or to the
    // owner's personal eSewa/Khalti wallet, then submits the transaction
    // reference; an admin reviews it and approves.
    'manual'=>[
        'enabled'=>(bool)env('MANUAL_PAYMENTS_ENABLED',true),
        'demo'=>$manualDemo,
        'esewa_id'=>($isStaging?null:$manualEsewaId) ?: ($manualDemo ? '9806800001' : null),
        'khalti_id'=>($isStaging?null:$manualKhaltiId) ?: ($manualDemo ? '9800000000' : null),
        'bank_details'=>($isStaging?null:$manualBankDetails) ?: ($manualDemo ? 'Demo Bank — Account 0000000000' : null),
    ],
];
