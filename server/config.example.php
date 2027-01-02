<?php

return [
    'app_env' => 'development',
    // '' at 45s.wkapp.com (the web folder is public/); '/45' at wkapp.com/45/.
    'base_path' => '',
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=forty_fives;charset=utf8mb4',
        'username' => 'replace_me',
        'password' => 'replace_me',
    ],
    'session' => [
        'cookie_name' => 'fortyfives_sid',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ],
    // Social auth providers. Leave empty string to disable a provider.
    'auth' => [
        // Google: create an OAuth 2.0 Web Client ID in Google Cloud Console.
        // Authorized JS origins: https://45s.wkapp.com
        // Authorized redirect URIs: https://45s.wkapp.com/lobby.html
        'google_client_id' => '',

        // Facebook: create a Web app in Meta for Developers.
        // Add 45s.wkapp.com as an App Domain; set Site URL to https://45s.wkapp.com/
        'facebook_app_id' => '',

        // Apple: create a Services ID in Apple Developer (requires paid membership).
        // Register 45s.wkapp.com, verify domain, set Return URL to https://45s.wkapp.com/lobby.html
        'apple_service_id' => '',
    ],
];
