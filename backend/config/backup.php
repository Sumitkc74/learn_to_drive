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
];
