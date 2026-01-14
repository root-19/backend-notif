<?php

use App\Models\User;
use App\Services\FirebaseService;
use App\Repositories\FirestoreUserRepository;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('firebase:create-admin', function () {
    $email = 'admin@gmail.com';
    $password = 'admin123';
    $name = 'Sender Admin';

    $this->info("Creating admin user: {$email}");
    $this->info("");

    try {
        $firebaseService = app(FirebaseService::class);
        $firestoreRepo = app(FirestoreUserRepository::class);

        // Check Firebase Service status
        $reflection = new \ReflectionClass($firebaseService);
        $authProperty = $reflection->getProperty('auth');
        $authProperty->setAccessible(true);
        $authAvailable = $authProperty->getValue($firebaseService) !== null;
        
        $this->info("Firebase Admin SDK Auth: " . ($authAvailable ? "✅ Available" : "❌ Not Available"));
        
        if (!$authAvailable) {
            $this->warn("");
            $this->warn("⚠️  WARNING: Firebase Admin SDK Auth is not initialized!");
            $this->warn("Will try to use REST API (requires Firebase Authentication enabled)");
            $this->warn("");
            $this->warn("To enable Firebase Authentication:");
            $this->warn("  1. Go to Firebase Console > Authentication > Get Started");
            $this->warn("  2. Enable Email/Password sign-in method");
            $this->warn("  3. Go to Google Cloud Console > Enable Identity Toolkit API");
            $this->warn("");
        }

        // Check if user already exists in Laravel DB
        $existingUser = User::where('email', $email)->first();
        if ($existingUser) {
            $this->warn("");
            $this->warn("User {$email} already exists in database!");
            $this->info("Firebase UID: " . ($existingUser->firebase_uid ?? 'N/A'));
            if (!$this->confirm('Do you want to update it?', true)) {
                return 0;
            }
        }

        // Create user in Firebase
        $this->info("");
        $this->info("Creating user in Firebase...");
        
        try {
            $firebaseUser = $firebaseService->createUser($email, $password, $name);
        } catch (\Kreait\Firebase\Exception\Auth\EmailExists $e) {
            $this->warn("");
            $this->warn("⚠️  User already exists in Firebase!");
            $this->info("Trying to get existing user...");
            
            // Try to get existing user
            try {
                $auth = $firebaseService->getAuth();
                if ($auth) {
                    $existingFirebaseUser = $auth->getUserByEmail($email);
                    $firebaseUser = [
                        'uid' => $existingFirebaseUser->uid,
                        'email' => $existingFirebaseUser->email,
                        'email_verified' => $existingFirebaseUser->emailVerified,
                        'name' => $existingFirebaseUser->displayName,
                    ];
                    $this->info("✅ Found existing Firebase user (UID: {$firebaseUser['uid']})");
                } else {
                    $this->error("Cannot get existing user - Auth not available");
                    return 1;
                }
            } catch (\Exception $e2) {
                $this->error("Failed to get existing user: " . $e2->getMessage());
                return 1;
            }
        } catch (\Exception $e) {
            $this->error("");
            $this->error("❌ Failed to create user in Firebase!");
            $this->error("Error: " . $e->getMessage());
            $this->error("Error Class: " . get_class($e));
            $this->error("");
            $this->error("Possible reasons:");
            $this->error("  1. Firebase Authentication not enabled in Firebase Console");
            $this->error("  2. Service account doesn't have proper permissions");
            $this->error("  3. Project ID mismatch (check service account vs config)");
            $this->error("");
            $this->error("Solution:");
            $this->error("  1. Go to Firebase Console > Authentication > Get Started");
            $this->error("  2. Enable Email/Password sign-in method");
            $this->error("  3. Verify service account has proper permissions");
            $this->error("");
            $this->error("Check logs for detailed error: storage/logs/laravel.log");
            Log::error('firebase:create-admin: Firebase user creation failed', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
            ]);
            return 1;
        }

        if (!$firebaseUser || !isset($firebaseUser['uid'])) {
            $this->error("");
            $this->error("❌ Failed to create user in Firebase!");
            $this->error("Response: " . json_encode($firebaseUser));
            Log::error('firebase:create-admin: Firebase user creation returned invalid response', [
                'response' => $firebaseUser,
            ]);
            return 1;
        }

        $this->info("✅ User created in Firebase Auth (UID: {$firebaseUser['uid']})");

        // Create/Update user in Laravel database
        $this->info("Creating user in Laravel database...");
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'firebase_uid' => $firebaseUser['uid'],
                'password' => Hash::make($password),
            ]
        );

        $this->info("✅ User created/updated in Laravel database (ID: {$user->id})");

        // Create user in Firestore
        $this->info("Creating user in Firestore...");
        try {
            $firestoreRepo->create([
                'firebase_uid' => $firebaseUser['uid'],
                'name' => $name,
                'email' => $email,
                'role' => 'admin',
            ]);
            $this->info("✅ User created in Firestore");
        } catch (\Exception $e) {
            $this->warn("⚠️  Failed to create user in Firestore: " . $e->getMessage());
            $this->warn("User is still created in Firebase Auth and Laravel DB");
        }

        $this->info("\n✅✅✅ Admin user created successfully! ✅✅✅");
        $this->info("Email: {$email}");
        $this->info("Password: {$password}");
        $this->info("Firebase UID: {$firebaseUser['uid']}");

        return 0;
    } catch (\Exception $e) {
        $this->error("Error: " . $e->getMessage());
        Log::error('firebase:create-admin: Exception', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
        return 1;
    }
})->purpose('Create admin user in Firebase, Laravel DB, and Firestore');

Artisan::command('firebase:fix-user-names', function () {
    $this->info("Fixing user names in Firestore (extracting from email if name is email)...");
    $this->info("");

    try {
        $firestoreRepo = app(FirestoreUserRepository::class);
        $firebaseService = app(FirebaseService::class);
        
        // Get all users from Laravel database
        $users = \App\Models\User::whereNotNull('firebase_uid')->get();
        
        $this->info("Found {$users->count()} users to check");
        $this->info("");
        
        $fixed = 0;
        $skipped = 0;
        
        foreach ($users as $user) {
            $needsFix = false;
            $newName = $user->name;
            
            // Check if name is email
            if (empty($user->name) || $user->name === $user->email || strtolower($user->name) === strtolower($user->email)) {
                $emailParts = explode('@', $user->email);
                $newName = ucfirst($emailParts[0]);
                $needsFix = true;
            }
            
            if ($needsFix) {
                $this->info("Fixing: {$user->email}");
                $this->info("  Old name: {$user->name}");
                $this->info("  New name: {$newName}");
                
                try {
                    // Update Laravel database
                    $user->name = $newName;
                    $user->save();
                    
                    // Update Firestore
                    $firestoreRepo->update($user->firebase_uid, [
                        'name' => $newName,
                    ]);
                    
                    $this->info("  ✅ Fixed!");
                    $fixed++;
                } catch (\Exception $e) {
                    $this->error("  ❌ Failed: " . $e->getMessage());
                }
                $this->info("");
            } else {
                $skipped++;
            }
        }
        
        $this->info("✅✅✅ Done! ✅✅✅");
        $this->info("Fixed: {$fixed}");
        $this->info("Skipped: {$skipped}");
        
        return 0;
    } catch (\Exception $e) {
        $this->error("Error: " . $e->getMessage());
        Log::error('firebase:create-admin: Exception', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
        return 1;
    }
})->purpose('Create admin user in Firebase, Laravel DB, and Firestore');
