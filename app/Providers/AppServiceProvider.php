<?php

namespace App\Providers;

use App\Services\FirebaseService;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Log;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Initialize Firestore users collection on startup
        $this->initializeFirestoreUsersCollection();
    }

    /**
     * Initialize Firestore users collection
     * Creates the collection by writing a test document if it doesn't exist
     */
    protected function initializeFirestoreUsersCollection(): void
    {
        Log::info('AppServiceProvider: ============================================');
        Log::info('AppServiceProvider: FIRESTORE INITIALIZATION CHECK');
        Log::info('AppServiceProvider: ============================================');
        
        try {
            $credentialsPath = config('firebase.credentials');
            $credentialsExists = file_exists($credentialsPath);
            $projectId = config('firebase.project_id');
            
            Log::info('AppServiceProvider: Configuration Check', [
                'credentials_path' => $credentialsPath,
                'credentials_exists' => $credentialsExists,
                'credentials_absolute_path' => $credentialsExists ? realpath($credentialsPath) : 'N/A',
                'project_id' => $projectId,
                'google_services_path' => config('firebase.google_services_path'),
                'google_services_exists' => file_exists(config('firebase.google_services_path')),
            ]);

            if (!$credentialsExists) {
                Log::error('AppServiceProvider: ❌ CREDENTIALS FILE NOT FOUND', [
                    'path' => $credentialsPath,
                    'action_required' => 'Download firebase-service-account.json from Firebase Console',
                    'steps' => [
                        '1. Go to Firebase Console > Project Settings > Service Accounts',
                        '2. Click "Generate new private key"',
                        '3. Save as firebase-service-account.json in backend-app folder',
                    ],
                ]);
                Log::info('AppServiceProvider: Firestore will NOT be available without credentials file');
                return;
            }

            // Validate credentials file
            try {
                $credentialsContent = file_get_contents($credentialsPath);
                $credentialsJson = json_decode($credentialsContent, true);
                
                if (json_last_error() !== JSON_ERROR_NONE) {
                    Log::error('AppServiceProvider: ❌ INVALID JSON IN CREDENTIALS FILE', [
                        'path' => $credentialsPath,
                        'json_error' => json_last_error_msg(),
                    ]);
                    return;
                }

                Log::info('AppServiceProvider: ✅ Credentials file is valid JSON', [
                    'credentials_project_id' => $credentialsJson['project_id'] ?? 'N/A',
                    'client_email' => $credentialsJson['client_email'] ?? 'N/A',
                    'has_private_key' => !empty($credentialsJson['private_key'] ?? ''),
                ]);
            } catch (\Exception $e) {
                Log::error('AppServiceProvider: ❌ FAILED TO READ CREDENTIALS FILE', [
                    'error' => $e->getMessage(),
                ]);
                return;
            }

            Log::info('AppServiceProvider: Attempting to get Firestore database instance...');
            $firebaseService = app(FirebaseService::class);
            $database = $firebaseService->getDatabase();

            if (!$database) {
                Log::error('AppServiceProvider: ❌ FIRESTORE DATABASE NOT INITIALIZED', [
                    'credentials_path' => $credentialsPath,
                    'credentials_exists' => $credentialsExists,
                    'possible_causes' => [
                        'Invalid credentials file',
                        'Missing required fields in credentials',
                        'Network connectivity issues',
                        'Firebase project access issues',
                    ],
                    'check_logs' => 'Look for FirebaseService initialization errors above',
                ]);
                return;
            }

            Log::info('AppServiceProvider: ✅ Firestore database initialized successfully', [
                'database_type' => get_class($database),
                'project_id' => $projectId,
            ]);

            Log::info('AppServiceProvider: Creating users collection initialization document...');
            
            // Always create/update initialization document to ensure collection exists
            $testDocRef = $database->collection('users')->document('_initialized');
            
            try {
                $testDocRef->set([
                    'initialized' => true,
                    'initialized_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                    'note' => 'This document initializes the users collection. It can be safely deleted.',
                    'project_id' => $projectId,
                    'server' => gethostname(),
                ], ['merge' => true]);

                Log::info('AppServiceProvider: ✅✅✅ SUCCESS ✅✅✅', [
                    'collection' => 'users',
                    'project_id' => $projectId,
                    'document_id' => '_initialized',
                    'status' => 'COLLECTION_CREATED',
                    'firebase_console' => 'Check Firebase Console > Firestore Database > users collection',
                ]);
            } catch (\Exception $e) {
                Log::error('AppServiceProvider: ❌ FAILED TO WRITE INITIALIZATION DOCUMENT', [
                    'error' => $e->getMessage(),
                    'error_class' => get_class($e),
                    'trace' => $e->getTraceAsString(),
                ]);
                throw $e;
            }
        } catch (\Google\Cloud\Core\Exception\ServiceException $e) {
            Log::error('AppServiceProvider: ❌ GOOGLE CLOUD SERVICE EXCEPTION', [
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
                'status' => method_exists($e, 'getStatus') ? $e->getStatus() : 'N/A',
                'trace' => $e->getTraceAsString(),
                'possible_causes' => [
                    'Invalid service account credentials',
                    'Service account lacks Firestore permissions',
                    'Firebase project billing issues',
                    'Network connectivity problems',
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('AppServiceProvider: ❌ GENERAL EXCEPTION DURING INITIALIZATION', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        } finally {
            Log::info('AppServiceProvider: ============================================');
            Log::info('AppServiceProvider: END FIRESTORE INITIALIZATION CHECK');
            Log::info('AppServiceProvider: ============================================');
        }
    }
}
