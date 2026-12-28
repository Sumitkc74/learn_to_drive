<?php

return [
    /*
    | Age public key (recipient) that backup archives are encrypted
    | with. Public by design: set BACKUP_AGE_PUBLIC_KEY to the same
    | age1 key used for the EcoVate/MealMate backups. The matching
    | private key stays with the owner and is never on the server.
    | When empty, backups are stored unencrypted, as before.
    */
    'age_public_key' => env('BACKUP_AGE_PUBLIC_KEY', ''),

    /*
    | Age binary. The Docker image installs it at /usr/local/bin/age.
    */
    'age_binary' => env('BACKUP_AGE_BINARY', 'age'),

    /*
    | Missed-run catch-up: the daily backup:check-overdue command
    | runs backup:r2 immediately when a backup is proven overdue or
    | missing (never when R2 is merely unlistable), at most once per
    | catch_up_min_interval_hours. Set BACKUP_CATCH_UP=0 for
    | alert-only behaviour.
    */
    'catch_up_enabled' => filter_var(env('BACKUP_CATCH_UP', true), FILTER_VALIDATE_BOOLEAN),
    'catch_up_min_interval_hours' => (int) env('BACKUP_CATCH_UP_MIN_INTERVAL_HOURS', 20),
];
