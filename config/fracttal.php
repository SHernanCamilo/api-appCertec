<?php

return [
    'glpi_url' => rtrim((string) env('GLPI_API_URL', env('GLPI_BASE_URL', '')), '/'),
    'glpi_app_token' => env('GLPI_APP_TOKEN', ''),
    'glpi_user_token' => env('GLPI_USER_TOKEN', ''),

    'auth_url' => env('FRACTTAL_AUTH_URL', 'https://one.fracttal.com/oauth/token'),
    'client_id' => env('FRACTTAL_CLIENT_ID', ''),
    'client_secret' => env('FRACTTAL_CLIENT_SECRET', ''),
    'api_url' => rtrim((string) env('FRACTTAL_API_URL', 'https://app.fracttal.com/api'), '/'),

    'timeout' => (int) env('FRACTTAL_TIMEOUT', 30),

    'integraciones_url' => rtrim((string) env('GLPI_INTEGRACIONES_URL', 'http://127.0.0.1/glpi-test/public/api.php/v3.0'), '/'),
    'integraciones_token_url' => rtrim((string) env('GLPI_INTEGRACIONES_TOKEN_URL', 'http://127.0.0.1/glpi-test/public/api.php/token'), '/'),
    'integraciones_client_id' => env('GLPI_INTEGRACIONES_CLIENT_ID', ''),
    'integraciones_client_secret' => env('GLPI_INTEGRACIONES_CLIENT_SECRET', ''),
    'integraciones_username' => env('GLPI_INTEGRACIONES_USERNAME', ''),
    'integraciones_password' => env('GLPI_INTEGRACIONES_PASSWORD', ''),
    'integraciones_scope' => env('GLPI_INTEGRACIONES_SCOPE', 'api'),
    'integraciones_app_token' => env('GLPI_INTEGRACIONES_APP_TOKEN'),
    'integraciones_user_token' => env('GLPI_INTEGRACIONES_USER_TOKEN'),

    'qsystem_url' => rtrim((string) env('QSYSTEM_API_URL', 'https://keeper.qsystems.co:8443/api/v1'), '/'),
    'qsystem_token' => env('QSYSTEM_API_TOKEN', ''),
];
