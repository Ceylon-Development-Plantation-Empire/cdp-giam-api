<?php

return [

    // GIAM and every project keep separate credentials, so no password or hash is sent to a
    // project. architecture.md 2.2.1 describes such a sync; turning this on restores it for
    // projects whose integration also has allow_giam_passwords.
    'password_sync' => (bool) env('GIAM_PROJECT_PASSWORD_SYNC', false),

    // Project roles GIAM never assigns, compared without case, spaces, dashes or underscores.
    'protected_roles' => ['superadmin'],

    /*
    |--------------------------------------------------------------------------
    | Approved Downstream Project Registry
    |--------------------------------------------------------------------------
    |
    | Canonical definitions of all downstream projects approved to integrate
    | with GIAM. This registry is the single source of truth consumed by:
    |   1. Operational single-project onboarding (giam:onboard-project {code})
    |   2. Fresh-environment / CI bootstrap seeding (ProjectRegistrySeeder)
    |
    | Only projects that really exist belong here. Add a new project when it is
    | built, then run: php artisan giam:onboard-project {code}
    |
    | SECURITY RULE:
    | This file must NEVER contain direct plaintext credentials or hardcoded
    | URLs. Every value comes from environment-backed configuration in
    | config/services.php, referenced by config key.
    |
    | required_credentials / required_settings map each field to the .env key
    | an operator must set. Missing values throw a clear error when onboarding.
    |
    */

    'definitions' => [

        'centrix' => [
            'name' => 'CENTRIX Logistics',
            'description' => 'Fleet Logistics, Freight Tracking and Operations Portal',
            'base_url_config_key' => 'services.centrix.frontend_url',
            'icon_url' => '/icons/centrix.svg',
            'status' => 'active',
            'integration' => [
                'api_url_config_key' => 'services.centrix.api_url',
                'auth_method' => 'bearer_token',
                'client_id_config_key' => 'services.centrix.client_id',
                'client_secret_config_key' => 'services.centrix.client_secret',
                'required_credentials' => [
                    'client_id' => 'CENTRIX_CLIENT_ID',
                    'client_secret' => 'CENTRIX_CLIENT_SECRET',
                ],
                'required_settings' => [
                    'base_url' => 'CENTRIX_FRONTEND_URL',
                    'api_url' => 'CENTRIX_API_BASE_URL',
                ],
                'redirect_uris_patterns' => [
                    '{base_url}/sso/callback',
                ],
                'sync_enabled' => true,
                'sso_enabled' => true,
                'status' => 'healthy',
            ],
        ],

    ],

];
