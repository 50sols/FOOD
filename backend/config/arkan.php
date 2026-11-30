<?php

return [
    // Real-source trials require explicit operator authorization after P0–P3 completion.
    // This is not a feature toggle for the native FOODEX platform.
    'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED', false),
];
