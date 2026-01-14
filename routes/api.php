<?php

use App\Http\Controllers\Auth\FirebaseAuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Firebase Authentication Routes
Route::prefix('firebase')->group(function () {
    // Test endpoint to verify API is working
    Route::get('/test', function () {
        return response()->json([
            'success' => true,
            'message' => 'API is working!',
            'timestamp' => now()->toIso8601String(),
        ])->header('Access-Control-Allow-Origin', '*');
    });
    
    // Test Firestore connection
    Route::get('/test-firestore', function () {
        try {
            $firebaseService = app(\App\Services\FirebaseService::class);
            $firestore = $firebaseService->getFirestore();
            $database = $firebaseService->getDatabase();
            
            $isInitialized = $firestore !== null && $database !== null;
            
            // Try to create a test document
            $testResult = null;
            $usersCollectionExists = false;
            
            if ($isInitialized) {
                try {
                    // Test general write
                    $testRef = $database->collection('_test')->document('connection');
                    $testRef->set([
                        'test' => true,
                        'timestamp' => now()->toIso8601String(),
                    ]);
                    $testResult = 'success';
                    // Clean up test document
                    $testRef->delete();
                    
                    // Check if users collection exists
                    try {
                        $usersRef = $database->collection('users')->document('_initialized');
                        $snapshot = $usersRef->snapshot();
                        $usersCollectionExists = $snapshot->exists();
                    } catch (\Exception $e) {
                        $usersCollectionExists = false;
                    }
                } catch (\Exception $e) {
                    $testResult = 'failed: ' . $e->getMessage();
                }
            }
            
            return response()->json([
                'success' => true,
                'firestore_initialized' => $isInitialized,
                'test_write' => $testResult,
                'users_collection_exists' => $usersCollectionExists,
                'credentials_path' => config('firebase.credentials'),
                'credentials_exists' => file_exists(config('firebase.credentials')),
                'project_id' => config('firebase.project_id'),
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500)->header('Access-Control-Allow-Origin', '*');
        }
    });
    
    // Initialize users collection manually
    Route::post('/init-users-collection', function () {
        try {
            $firebaseService = app(\App\Services\FirebaseService::class);
            $database = $firebaseService->getDatabase();
            
            if (!$database) {
                return response()->json([
                    'success' => false,
                    'error' => 'Firestore database not initialized',
                    'check' => 'Verify firebase-service-account.json exists and is valid',
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
            
            // Create initialization document
            $initRef = $database->collection('users')->document('_initialized');
            $initRef->set([
                'initialized' => true,
                'initialized_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
                'note' => 'This document initializes the users collection. It can be safely deleted.',
                'project_id' => config('firebase.project_id'),
            ], ['merge' => true]);
            
            return response()->json([
                'success' => true,
                'message' => 'Users collection initialized successfully',
                'collection' => 'users',
                'document_id' => '_initialized',
                'project_id' => config('firebase.project_id'),
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
            ], 500)->header('Access-Control-Allow-Origin', '*');
        }
    });
    
    Route::post('/register', [FirebaseAuthController::class, 'register'])->name('api.firebase.register');
    Route::post('/login', [FirebaseAuthController::class, 'login'])->name('api.firebase.login');
    Route::post('/logout', [FirebaseAuthController::class, 'logout'])->name('api.firebase.logout');
    Route::get('/user', [FirebaseAuthController::class, 'user'])->name('api.firebase.user');
    
    // Create admin user endpoint (for development/testing)
    Route::post('/create-admin', function () {
        try {
            $email = 'admin@gmail.com';
            $password = 'admin123';
            $name = 'Sender Admin';

            $firebaseService = app(\App\Services\FirebaseService::class);
            $firestoreRepo = app(\App\Repositories\FirestoreUserRepository::class);

            // Check if user already exists
            $existingUser = \App\Models\User::where('email', $email)->first();
            if ($existingUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin user already exists',
                    'user' => $existingUser,
                ], 409)->header('Access-Control-Allow-Origin', '*');
            }

            // Create user in Firebase
            $firebaseUser = $firebaseService->createUser($email, $password, $name);

            if (!$firebaseUser || !isset($firebaseUser['uid'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create user in Firebase',
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }

            // Create user in Laravel database
            $user = \App\Models\User::create([
                'name' => $name,
                'email' => $email,
                'firebase_uid' => $firebaseUser['uid'],
                'password' => \Illuminate\Support\Facades\Hash::make($password),
            ]);

            // Create user in Firestore
            try {
                $firestoreRepo->create([
                    'firebase_uid' => $firebaseUser['uid'],
                    'name' => $name,
                    'email' => $email,
                    'role' => 'admin',
                ]);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to create admin in Firestore', [
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Admin user created successfully',
                'user' => $user,
                'firebase_uid' => $firebaseUser['uid'],
            ], 201)->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create admin user: ' . $e->getMessage(),
            ], 500)->header('Access-Control-Allow-Origin', '*');
        }
    });

    // Application routes
    Route::prefix('application')->group(function () {
        // Save application to Firestore
        Route::post('/save', function () {
            try {
                $request = request();
                
                $appData = [
                    'name' => $request->input('name'),
                    'package' => $request->input('package') ?? $request->input('packageName'),
                    'packageName' => $request->input('package') ?? $request->input('packageName'),
                    'version' => $request->input('version'),
                    'icon' => $request->input('icon'),
                    'userId' => $request->input('user_id'),
                ];

                if (empty($appData['name']) || empty($appData['package'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Name and package are required',
                    ], 400)->header('Access-Control-Allow-Origin', '*');
                }

                $appRepository = app(\App\Repositories\FirestoreApplicationRepository::class);
                $savedApp = $appRepository->createOrUpdate($appData);

                return response()->json([
                    'success' => true,
                    'message' => 'Application saved successfully',
                    'application' => $savedApp,
                ], 201)->header('Access-Control-Allow-Origin', '*');
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Failed to save application', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to save application: ' . $e->getMessage(),
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
        });

        // Get all applications
        Route::get('/all', function () {
            try {
                $appRepository = app(\App\Repositories\FirestoreApplicationRepository::class);
                $apps = $appRepository->getAll();

                return response()->json([
                    'success' => true,
                    'applications' => $apps,
                    'count' => count($apps),
                ])->header('Access-Control-Allow-Origin', '*');
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to get applications: ' . $e->getMessage(),
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
        });
    });

    // Notification routes
    Route::prefix('notification')->group(function () {
        // Save notification to Firestore
        Route::post('/save', function () {
            try {
                $request = request();
                $firebaseService = app(\App\Services\FirebaseService::class);
                $database = $firebaseService->getDatabase();
                
                if (!$database) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Firestore database not initialized',
                    ], 500)->header('Access-Control-Allow-Origin', '*');
                }

                $notificationData = [
                    'appName' => $request->input('appName') ?? $request->input('app_name'),
                    'appPackage' => $request->input('appPackage') ?? $request->input('app_package'),
                    'title' => $request->input('title'),
                    'message' => $request->input('message') ?? $request->input('body'),
                    'userId' => $request->input('userId') ?? $request->input('user_id'),
                    'timestamp' => $request->input('timestamp') ?? now()->toIso8601String(),
                ];

                if (empty($notificationData['appPackage']) || empty($notificationData['title'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'App package and title are required',
                    ], 400)->header('Access-Control-Allow-Origin', '*');
                }

                // Create document ID from timestamp and package
                $documentId = $notificationData['appPackage'] . '_' . str_replace([':', '-', '.'], '', $notificationData['timestamp']);
                
                $notificationRef = $database->collection('notifications')->document($documentId);
                $notificationRef->set([
                    'app_name' => $notificationData['appName'],
                    'app_package' => $notificationData['appPackage'],
                    'title' => $notificationData['title'],
                    'message' => $notificationData['message'],
                    'user_id' => $notificationData['userId'],
                    'timestamp' => $notificationData['timestamp'],
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ], ['merge' => true]);

                return response()->json([
                    'success' => true,
                    'message' => 'Notification saved successfully',
                    'notification' => [
                        'id' => $documentId,
                        ...$notificationData,
                    ],
                ], 201)->header('Access-Control-Allow-Origin', '*');
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Failed to save notification', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to save notification: ' . $e->getMessage(),
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
        });

        // Get all notifications
        Route::get('/all', function () {
            try {
                $request = request();
                $userId = $request->query('user_id');
                
                $firebaseService = app(\App\Services\FirebaseService::class);
                $database = $firebaseService->getDatabase();
                
                if (!$database) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Firestore database not initialized',
                    ], 500)->header('Access-Control-Allow-Origin', '*');
                }

                $notificationsRef = $database->collection('notifications');
                
                // If userId provided, filter by user_id
                if ($userId) {
                    $query = $notificationsRef->where('user_id', '=', $userId);
                } else {
                    $query = $notificationsRef;
                }
                
                $snapshot = $query->orderBy('timestamp', 'DESC')->limit(100)->documents();
                
                $notifications = [];
                foreach ($snapshot as $document) {
                    if ($document->exists()) {
                        $data = $document->data();
                        $notifications[] = [
                            'id' => $document->id(),
                            'document_id' => $document->id(),
                            'appName' => $data['app_name'] ?? $data['appName'] ?? '',
                            'appPackage' => $data['app_package'] ?? $data['appPackage'] ?? '',
                            'title' => $data['title'] ?? '',
                            'message' => $data['message'] ?? $data['body'] ?? '',
                            'timestamp' => $data['timestamp'] ?? $data['created_at'] ?? '',
                            'userId' => $data['user_id'] ?? $data['userId'] ?? null,
                        ];
                    }
                }

                return response()->json([
                    'success' => true,
                    'notifications' => $notifications,
                    'count' => count($notifications),
                ])->header('Access-Control-Allow-Origin', '*');
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Failed to get notifications', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to get notifications: ' . $e->getMessage(),
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
        });

        // Delete notification
        Route::delete('/delete/{id}', function ($id) {
            try {
                $firebaseService = app(\App\Services\FirebaseService::class);
                $database = $firebaseService->getDatabase();
                
                if (!$database) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Firestore database not initialized',
                    ], 500)->header('Access-Control-Allow-Origin', '*');
                }

                $notificationRef = $database->collection('notifications')->document($id);
                $notificationRef->delete();

                return response()->json([
                    'success' => true,
                    'message' => 'Notification deleted successfully',
                ])->header('Access-Control-Allow-Origin', '*');
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete notification: ' . $e->getMessage(),
                ], 500)->header('Access-Control-Allow-Origin', '*');
            }
        });
    });
});

