<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Firebase Project Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may specify your Firebase project configuration.
    | These values are used to authenticate with Firebase services.
    |
    */

    'project_id' => env('FIREBASE_PROJECT_ID'),
    'api_key' => env('FIREBASE_API_KEY'),
    'storage_bucket' => env('FIREBASE_STORAGE_BUCKET'),
    
    /*
    |--------------------------------------------------------------------------
    | Google Services JSON
    |--------------------------------------------------------------------------
    |
    | Path to your google-services.json file.
    | This file contains client-side Firebase configuration.
    | The backend will automatically extract API key and project info from this file.
    |
    */

    'google_services_path' => env('FIREBASE_GOOGLE_SERVICES_PATH', base_path('google-services.json')),
    
    /*
    |--------------------------------------------------------------------------
    | Firebase Service Account
    |--------------------------------------------------------------------------
    |
    | Path to your Firebase service account JSON file.
    | This is required for Firestore operations.
    |
    */

    'credentials' => base_path(env('FIREBASE_CREDENTIALS', 'firebase-service-account.json')),

    /*
    |--------------------------------------------------------------------------
    | Firebase Auth Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Firebase Authentication.
    |
    */

    'auth' => [
        'verify_id_token' => env('FIREBASE_VERIFY_ID_TOKEN', true),
    ],
];

