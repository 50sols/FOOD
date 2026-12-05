<?php

return [
    // Real-source trials require explicit operator authorization after P0–P3 completion.
    // This is not a feature toggle for the native FOODEX platform.
    'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED', false),
    // Must remain OFF until source schema, inventory and release compatibility are certified.
    'allow_runtime_authority' => env('ARKAN_RUNTIME_AUTHORITY_APPROVED', false),
    // Preview trial approval does not authorize unattended additive imports.
    'allow_scheduled_apply' => env('ARKAN_SCHEDULED_APPLY_APPROVED', false),
];
