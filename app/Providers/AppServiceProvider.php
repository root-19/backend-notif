<?php

namespace App\Providers;

use App\Services\FirebaseService;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singleton: FirebaseService initializes once per process.
        // Without this it re-inits on every request (reads JSON, builds JWT, contacts Google).
        $this->app->singleton(FirebaseService::class);
    }

    public function boot(): void
    {
        // Only run the Firestore collection bootstrap once per day.
        // Previously this ran a Firestore write on EVERY request.
        if (!Cache::has('firestore_initialized')) {
            $this->initializeFirestoreUsersCollection();
        }
    }

    protected function initializeFirestoreUsersCollection(): void
    {
        try {
            $credentialsPath = config('firebase.credentials');

            if (!file_exists($credentialsPath)) {
                Log::error('AppServiceProvider: Credentials file not found', ['path' => $credentialsPath]);
                return;
            }

            $firebaseService = app(FirebaseService::class);
            $database = $firebaseService->getDatabase();

            if (!$database) {
                Log::warning('AppServiceProvider: Firestore not available, skipping collection init');
                return;
            }

            $database->collection('users')->document('_initialized')->set([
                'initialized'    => true,
                'initialized_at' => now()->toIso8601String(),
                'updated_at'     => now()->toIso8601String(),
            ], ['merge' => true]);

            // Cache for 24 hours so we never write this on every request again
            Cache::put('firestore_initialized', true, now()->addDay());

            Log::info('AppServiceProvider: Firestore users collection initialized');
        } catch (\Exception $e) {
            Log::error('AppServiceProvider: Firestore init failed', ['error' => $e->getMessage()]);
        }
    }
}
