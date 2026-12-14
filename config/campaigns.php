<?php

return [
    // Enable only after validating the provider and the authorization collection process.
    'enabled' => env('CAMPAIGNS_ENABLED', false),
    'max_interval_seconds' => 86400,
];
