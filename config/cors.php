<?php

// Allowed front-end origins come only from .env (comma-separated), in every environment.
// Example: CORS_ALLOWED_ORIGINS=http://localhost:3000,http://localhost:3001
// Unset = no cross-origin browser access. Wildcard '*' is always dropped.
$origins = array_values(array_filter(
    array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))),
    fn ($o) => $o !== '' && $o !== '*'
));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 86400,

    'supports_credentials' => (bool) env('CORS_SUPPORTS_CREDENTIALS', true),

];
