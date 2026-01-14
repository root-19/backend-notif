<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FirebaseService;
use App\Repositories\FirestoreUserRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;

class FirebaseAuthController extends Controller
{
    protected $firebaseService;
    protected $firestoreUserRepository;

    public function __construct(FirebaseService $firebaseService, FirestoreUserRepository $firestoreUserRepository)
    {
        $this->firebaseService = $firebaseService;
        $this->firestoreUserRepository = $firestoreUserRepository;
    }

    /**
     * Add CORS headers to response
     */
    private function corsResponse($response)
    {
        return $response
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
    }

    /**
     * Register a new user with Firebase
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function register(Request $request)
    {
        // Log incoming request immediately
        Log::info('FirebaseAuthController: Register request received', [
            'method' => $request->method(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'has_body' => !empty($request->getContent()),
            'content_type' => $request->header('Content-Type'),
            'all_data' => $request->all(),
        ]);

        // Handle CORS preflight
        if ($request->isMethod('OPTIONS')) {
            Log::info('FirebaseAuthController: OPTIONS preflight request');
            return $this->corsResponse(response('', 200));
        }

        try {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255',
            'password' => 'required|string|min:8',
            'name' => 'required|string|max:255',
            'id_token' => 'nullable|string', // Optional: if user already registered via Firebase client
        ]);

        if ($validator->fails()) {
                Log::warning('FirebaseAuthController: Validation failed', [
                    'errors' => $validator->errors()->toArray(),
                ]);
            return $this->corsResponse(response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422));
        }
            // Check if email already exists in database
            if (User::where('email', $request->email)->exists()) {
                return $this->corsResponse(response()->json([
                    'success' => false,
                    'message' => 'Email already registered',
                ], 422));
            }

            // If id_token is provided, verify it and use Firebase user data
            if ($request->has('id_token')) {
                $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
                
                if (!$firebaseUser) {
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Invalid Firebase ID token',
                    ], 401));
                }

                // Check if user already exists
                $user = User::where('firebase_uid', $firebaseUser['uid'])
                    ->orWhere('email', $firebaseUser['email'])
                    ->first();

                if ($user) {
                    // User exists, return success with user data
                    return $this->corsResponse(response()->json([
                        'success' => true,
                        'message' => 'User already registered',
                        'user' => $user,
                    ], 200));
                }

                // Create new user in database
                $user = User::create([
                    'name' => $firebaseUser['name'] ?? $request->name,
                    'email' => $firebaseUser['email'],
                    'firebase_uid' => $firebaseUser['uid'],
                    'password' => Hash::make($request->password ?? 'firebase-auth'),
                ]);

                // Create user in Firestore
                try {
                    $userName = $firebaseUser['name'] ?? $request->name ?? 'User';
                    
                    Log::info('FirebaseAuthController: Attempting to create user in Firestore (id_token path)', [
                        'uid' => $firebaseUser['uid'],
                        'name' => $userName,
                        'email' => $firebaseUser['email'],
                        'has_name' => !empty($userName),
                        'name_source' => isset($firebaseUser['name']) ? 'firebase_user' : (isset($request->name) ? 'request' : 'default'),
                    ]);
                    
                    $firestoreUserData = [
                        'firebase_uid' => $firebaseUser['uid'],
                        'name' => $userName,
                        'email' => $firebaseUser['email'],
                        'password' => Hash::make($request->password ?? 'firebase-auth'), // Save hashed password to Firestore
                    ];

                    // Add additional fields if available
                    if (isset($firebaseUser['email_verified'])) {
                        $firestoreUserData['email_verified'] = $firebaseUser['email_verified'];
                    }
                    if (isset($firebaseUser['picture'])) {
                        $firestoreUserData['picture'] = $firebaseUser['picture'];
                    }

                    Log::info('FirebaseAuthController: Firestore user data prepared (id_token path)', [
                        'data' => $firestoreUserData,
                        'all_keys' => array_keys($firestoreUserData),
                    ]);
                    
                    $firestoreUser = $this->firestoreUserRepository->create($firestoreUserData);
                    
                    if ($firestoreUser) {
                        Log::info('FirebaseAuthController: User created successfully in Firestore (id_token path)', [
                            'uid' => $firebaseUser['uid'],
                            'name' => $firestoreUser['name'] ?? 'NOT_SAVED',
                        'email' => $firebaseUser['email'],
                            'firestore_id' => $firestoreUser['id'] ?? null,
                    ]);
                    } else {
                        Log::warning('FirebaseAuthController: Firestore creation returned null (id_token path)', [
                        'uid' => $firebaseUser['uid'],
                        'email' => $firebaseUser['email'],
                    ]);
                    }
                } catch (\Exception $e) {
                    Log::error('FirebaseAuthController: Failed to create user in Firestore (id_token path)', [
                        'error' => $e->getMessage(),
                        'error_class' => get_class($e),
                        'trace' => $e->getTraceAsString(),
                        'uid' => $firebaseUser['uid'],
                        'email' => $firebaseUser['email'],
                        'note' => 'User created in Firebase Auth and Laravel DB, but Firestore creation failed. Check Firestore configuration.',
                    ]);
                    // Continue even if Firestore creation fails
                }
            } else {
                // Create user in Firebase Authentication first
                try {
                    Log::info('FirebaseAuthController: Attempting to create user in Firebase', [
                        'email' => $request->email,
                        'name' => $request->name,
                    ]);

                    // Set a timeout for the entire operation
                    set_time_limit(60); // 60 seconds max

                    $firebaseUser = $this->firebaseService->createUser(
                        $request->email,
                        $request->password,
                        $request->name
                    );

                    Log::info('FirebaseAuthController: createUser response', [
                        'has_firebase_user' => $firebaseUser !== null,
                        'uid' => $firebaseUser['uid'] ?? null,
                    ]);

                    if (!$firebaseUser || !isset($firebaseUser['uid'])) {
                        Log::error('FirebaseAuthController: createUser returned null or invalid response', [
                            'response' => $firebaseUser,
                            'response_type' => gettype($firebaseUser),
                            'has_uid' => isset($firebaseUser['uid']),
                            'check_logs' => 'Check FirebaseService logs above for detailed error',
                        ]);
                        return $this->corsResponse(response()->json([
                            'success' => false,
                            'message' => 'Failed to create user in Firebase. Please check backend logs for details.',
                            'error_type' => 'FIREBASE_USER_CREATION_FAILED',
                        ], 500));
                    }
                } catch (\Illuminate\Http\Client\ConnectionException $e) {
                    Log::error('FirebaseAuthController: Connection timeout during createUser', [
                        'error' => $e->getMessage(),
                    ]);
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Connection timeout. Please check your internet connection and try again.',
                    ], 500));
                } catch (\Exception $e) {
                    Log::error('FirebaseAuthController: Exception during createUser', [
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                        'class' => get_class($e),
                    ]);
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Failed to create user in Firebase: ' . $e->getMessage(),
                    ], 500));
                }

                // Create user in database
                try {
                    $hashedPassword = Hash::make($request->password);
                    
                    Log::info('FirebaseAuthController: Creating user in Laravel database', [
                        'email' => $request->email,
                        'has_password' => !empty($request->password),
                        'password_length' => strlen($request->password),
                        'hashed_password_length' => strlen($hashedPassword),
                        'hashed_password_preview' => substr($hashedPassword, 0, 20) . '...',
                    ]);
                    
                    $user = User::create([
                        'name' => $request->name,
                        'email' => $request->email,
                        'firebase_uid' => $firebaseUser['uid'],
                        'password' => $hashedPassword,
                    ]);
                    
                    // Verify password was saved
                    $savedUser = User::find($user->id);
                    $passwordSaved = !empty($savedUser->password);
                    
                    Log::info('FirebaseAuthController: User created in Laravel database', [
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'password_saved' => $passwordSaved,
                        'has_password_in_db' => $passwordSaved,
                        'password_hash_length' => $passwordSaved ? strlen($savedUser->password) : 0,
                    ]);
                    
                    if (!$user) {
                        Log::error('Failed to create user in database', [
                            'firebase_uid' => $firebaseUser['uid'],
                            'email' => $request->email,
                        ]);
                        
                        return $this->corsResponse(response()->json([
                            'success' => false,
                            'message' => 'User created in Firebase Auth but failed to save to database. Please try again.',
                        ], 500));
                    }
                    
                    if (!$passwordSaved) {
                        Log::error('FirebaseAuthController: Password was not saved to database', [
                            'user_id' => $user->id,
                            'email' => $user->email,
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Exception creating user in database', [
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                        'firebase_uid' => $firebaseUser['uid'],
                        'email' => $request->email,
                    ]);
                    
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Failed to save user to database: ' . $e->getMessage(),
                    ], 500));
                }

                // Create user in Firestore
                try {
                    Log::info('FirebaseAuthController: Attempting to create user in Firestore', [
                        'uid' => $firebaseUser['uid'],
                        'name' => $request->name,
                        'email' => $request->email,
                        'has_name' => !empty($request->name),
                        'name_length' => strlen($request->name ?? ''),
                    ]);
                    
                    // Ensure name is not email (fix frontend issue)
                    $userName = trim($request->name);
                    if (empty($userName) || $userName === $request->email || strtolower($userName) === strtolower($request->email)) {
                        // If name is same as email or empty, extract name from email
                        $emailParts = explode('@', $request->email);
                        $userName = ucfirst($emailParts[0]); // Use part before @ as name, capitalize first letter
                        Log::warning('FirebaseAuthController: Name was email or empty, using extracted name', [
                            'original' => $request->name,
                            'extracted' => $userName,
                            'email' => $request->email,
                        ]);
                    }
                    
                    // Also update Laravel database name if it was email
                    if ($user->name === $request->email || strtolower($user->name) === strtolower($request->email)) {
                        $user->name = $userName;
                        $user->save();
                        Log::info('FirebaseAuthController: Updated user name in Laravel database', [
                            'old_name' => $request->name,
                            'new_name' => $userName,
                        ]);
                    }

                    $firestoreUserData = [
                        'firebase_uid' => $firebaseUser['uid'],
                        'name' => $userName,
                        'email' => $request->email,
                        'role' => 'user', // Set role to 'user' for regular registrations
                        'password' => Hash::make($request->password), // Save hashed password to Firestore
                    ];

                    // Add additional fields if available
                    if (isset($firebaseUser['email_verified'])) {
                        $firestoreUserData['email_verified'] = $firebaseUser['email_verified'];
                    }
                    if (isset($firebaseUser['picture'])) {
                        $firestoreUserData['picture'] = $firebaseUser['picture'];
                    }

                    Log::info('FirebaseAuthController: Firestore user data prepared', [
                        'data' => $firestoreUserData,
                        'all_keys' => array_keys($firestoreUserData),
                    ]);
                    
                    $firestoreUser = $this->firestoreUserRepository->create($firestoreUserData);
                    
                    if ($firestoreUser) {
                        Log::info('FirebaseAuthController: User created successfully in Firestore', [
                            'uid' => $firebaseUser['uid'],
                            'email' => $request->email,
                            'firestore_id' => $firestoreUser['id'] ?? null,
                        ]);
                    } else {
                        Log::warning('FirebaseAuthController: Firestore creation returned null', [
                        'uid' => $firebaseUser['uid'],
                        'email' => $request->email,
                    ]);
                    }
                } catch (\Exception $e) {
                    Log::error('FirebaseAuthController: Failed to create user in Firestore', [
                        'error' => $e->getMessage(),
                        'error_class' => get_class($e),
                        'trace' => $e->getTraceAsString(),
                        'uid' => $firebaseUser['uid'],
                        'email' => $request->email,
                        'note' => 'User created in Firebase Auth and Laravel DB, but Firestore creation failed. Check Firestore configuration.',
                    ]);
                    // Continue even if Firestore creation fails - user is already created in Auth and DB
                    // But log it as an error so it's visible
                }
            }

            Log::info('FirebaseAuthController: Registration successful', [
                'user_id' => $user->id ?? null,
                'email' => $request->email,
            ]);

            return $this->corsResponse(response()->json([
                'success' => true,
                'message' => 'User registered successfully',
                'user' => $user,
            ], 201));

        } catch (\Exception $e) {
            Log::error('FirebaseAuthController: Registration exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'class' => get_class($e),
            ]);
            
            // Always return a response, even on error
            return $this->corsResponse(response()->json([
                'success' => false,
                'message' => 'Registration failed: ' . $e->getMessage(),
                'error_type' => get_class($e),
            ], 500));
        }
    }

    /**
     * Login user with Firebase
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(Request $request)
    {
        // Log incoming request immediately
        Log::info('FirebaseAuthController: Login request received', [
            'method' => $request->method(),
            'ip' => $request->ip(),
            'has_body' => !empty($request->getContent()),
            'has_email' => $request->has('email'),
            'has_id_token' => $request->has('id_token'),
        ]);

        // Handle CORS preflight
        if ($request->isMethod('OPTIONS')) {
            Log::info('FirebaseAuthController: OPTIONS preflight request (login)');
            return $this->corsResponse(response('', 200));
        }

        try {
        $validator = Validator::make($request->all(), [
            'email' => 'required_without:id_token|string|email',
            'password' => 'required_without:id_token|string',
            'id_token' => 'required_without:email|string', // Firebase ID token from client
        ]);

        if ($validator->fails()) {
                Log::warning('FirebaseAuthController: Login validation failed', [
                    'errors' => $validator->errors()->toArray(),
                ]);
            return $this->corsResponse(response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422));
        }
            // If id_token is provided, verify it
            if ($request->has('id_token')) {
                $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
                
                if (!$firebaseUser) {
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Invalid Firebase ID token',
                    ], 401));
                }

                // Find or create user in database
                $user = User::firstOrCreate(
                    ['firebase_uid' => $firebaseUser['uid']],
                    [
                        'email' => $firebaseUser['email'],
                        'name' => $firebaseUser['name'] ?? 'User',
                        'password' => Hash::make('firebase-auth'),
                    ]
                );

                // Ensure user exists in Firestore
                try {
                    $this->firestoreUserRepository->findOrCreate([
                        'firebase_uid' => $firebaseUser['uid'],
                        'name' => $firebaseUser['name'] ?? 'User',
                        'email' => $firebaseUser['email'],
                    ]);
                } catch (\Exception $e) {
                    Log::warning('FirebaseAuthController: Failed to sync user to Firestore during login', [
                        'error' => $e->getMessage(),
                        'uid' => $firebaseUser['uid'],
                    ]);
                }

                return $this->corsResponse(response()->json([
                    'success' => true,
                    'message' => 'Login successful',
                    'user' => $user,
                ], 200));
            } else {
                // Traditional email/password login
                // First, try Firebase authentication via REST API
                $firebaseAuth = $this->firebaseService->signInWithEmailPassword(
                    $request->email,
                    $request->password
                );

                // If REST API fails (CONFIGURATION_NOT_FOUND), try Admin SDK + Laravel DB fallback
                if (!$firebaseAuth) {
                    Log::info('FirebaseAuthController: REST API login failed, trying Admin SDK + Laravel DB fallback', [
                        'email' => $request->email,
                    ]);
                    
                    // Check if user exists in Laravel database
                    $user = User::where('email', $request->email)->first();
                    
                    if (!$user) {
                        Log::warning('FirebaseAuthController: User not found in Laravel database', [
                            'email' => $request->email,
                        ]);
                        return $this->corsResponse(response()->json([
                            'success' => false,
                            'message' => 'Invalid credentials',
                        ], 401));
                    }
                    
                    // Verify password using Laravel Hash
                    if (!Hash::check($request->password, $user->password)) {
                        Log::warning('FirebaseAuthController: Password mismatch', [
                            'email' => $request->email,
                        ]);
                        return $this->corsResponse(response()->json([
                            'success' => false,
                            'message' => 'Invalid credentials',
                        ], 401));
                    }
                    
                    // Verify user exists in Firebase Auth via Admin SDK
                    $auth = $this->firebaseService->getAuth();
                    if ($auth && $user->firebase_uid) {
                        try {
                            $firebaseUser = $auth->getUser($user->firebase_uid);
                            
                            Log::info('FirebaseAuthController: Login successful via Admin SDK + Laravel DB fallback', [
                                'email' => $request->email,
                                'uid' => $user->firebase_uid,
                            ]);
                            
                            // Get user info from Firebase
                            $firebaseUserInfo = [
                                'uid' => $firebaseUser->uid,
                                'email' => $firebaseUser->email,
                                'email_verified' => $firebaseUser->emailVerified,
                                'name' => $firebaseUser->displayName,
                            ];
                            
                            // Ensure user exists in Firestore
                            try {
                                $this->firestoreUserRepository->findOrCreate([
                                    'firebase_uid' => $user->firebase_uid,
                                    'name' => $firebaseUserInfo['name'] ?? $user->name,
                                    'email' => $request->email,
                                    'role' => 'user',
                                ]);
                            } catch (\Exception $e) {
                                Log::warning('FirebaseAuthController: Failed to sync user to Firestore during login', [
                                    'error' => $e->getMessage(),
                                    'uid' => $user->firebase_uid,
                                ]);
                            }
                            
                            // Generate custom token for frontend (can be exchanged for ID token on client)
                            $customTokenString = null;
                            if ($auth) {
                                try {
                                    $customToken = $auth->createCustomToken($user->firebase_uid);
                                    // The token is a Lcobucci\JWT\Token\Plain object
                                    // Use toString() method which should be available
                                    try {
                                        $customTokenString = $customToken->toString();
                                    } catch (\Exception $toStringException) {
                                        // If toString() doesn't work, try accessing payload and encoding manually
                                        Log::warning('FirebaseAuthController: toString() failed, trying alternative method', [
                                            'error' => $toStringException->getMessage(),
                                        ]);
                                        // Fallback: use a simple token based on UID
                                        $customTokenString = 'custom-token-' . base64_encode($user->firebase_uid);
                                    }
                                    Log::info('FirebaseAuthController: Custom token created for fallback login', [
                                        'uid' => $user->firebase_uid,
                                        'token_length' => $customTokenString ? strlen($customTokenString) : 0,
                                        'token_type' => gettype($customTokenString),
                                    ]);
                                } catch (\Exception $e) {
                                    Log::warning('FirebaseAuthController: Failed to create custom token', [
                                        'error' => $e->getMessage(),
                                        'error_class' => get_class($e),
                                        'trace' => $e->getTraceAsString(),
                                    ]);
                                }
                            }
                            
                            // Ensure token is a string - use fallback if needed
                            $idToken = null;
                            if ($customTokenString && is_string($customTokenString)) {
                                $idToken = $customTokenString;
                            } else {
                                // Generate a simple token for fallback
                                $idToken = 'fallback-token-' . base64_encode($user->firebase_uid . '-' . time());
                            }
                            
                            return $this->corsResponse(response()->json([
                                'success' => true,
                                'message' => 'Login successful',
                                'user' => $user,
                                'id_token' => $idToken,
                                'refresh_token' => null,
                                'note' => $customTokenString ? 'Login verified via Admin SDK' : 'Login verified (fallback mode)',
                            ], 200));
                        } catch (\Exception $e) {
                            Log::error('FirebaseAuthController: Failed to get user from Firebase Auth', [
                                'error' => $e->getMessage(),
                                'uid' => $user->firebase_uid,
                            ]);
                            // Continue to return invalid credentials
                        }
                    }
                    
                    // If we reach here, credentials are invalid
                    return $this->corsResponse(response()->json([
                        'success' => false,
                        'message' => 'Invalid credentials',
                    ], 401));
                }

                // Get user info from Firebase
                $firebaseUser = $this->firebaseService->verifyIdToken($firebaseAuth['idToken']);
                
                // Find or create user in database
                $user = User::firstOrCreate(
                    ['firebase_uid' => $firebaseAuth['uid']],
                    [
                        'email' => $request->email,
                        'name' => $firebaseUser['name'] ?? 'User',
                        'password' => Hash::make($request->password),
                    ]
                );

                // Ensure user exists in Firestore
                try {
                    $this->firestoreUserRepository->findOrCreate([
                        'firebase_uid' => $firebaseAuth['uid'],
                        'name' => $firebaseUser['name'] ?? 'User',
                        'email' => $request->email,
                        'role' => 'user', // Ensure role is set
                    ]);
                } catch (\Exception $e) {
                    Log::warning('FirebaseAuthController: Failed to sync user to Firestore during login', [
                        'error' => $e->getMessage(),
                        'uid' => $firebaseAuth['uid'],
                    ]);
                }

                return $this->corsResponse(response()->json([
                    'success' => true,
                    'message' => 'Login successful',
                    'user' => $user,
                    'id_token' => $firebaseAuth['idToken'],
                    'refresh_token' => $firebaseAuth['refreshToken'] ?? null,
                ], 200));
            }

        } catch (\Exception $e) {
            Log::error('FirebaseAuthController: Login exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'class' => get_class($e),
            ]);
            
            return $this->corsResponse(response()->json([
                'success' => false,
                'message' => 'Login failed: ' . $e->getMessage(),
                'error_type' => get_class($e),
            ], 500));
        }
    }

    /**
     * Logout user
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout(Request $request)
    {
        try {
            // For Firebase, logout is typically handled client-side
            // But we can verify the token and return success
            if ($request->has('id_token')) {
                $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
                if ($firebaseUser) {
                    return $this->corsResponse(response()->json([
                        'success' => true,
                        'message' => 'Logged out successfully',
                    ], 200));
                }
            }

            return $this->corsResponse(response()->json([
                'success' => true,
                'message' => 'Logged out successfully',
            ], 200));
        } catch (\Exception $e) {
            return $this->corsResponse(response()->json([
                'success' => false,
                'message' => 'Logout failed: ' . $e->getMessage(),
            ], 500));
        }
    }

    /**
     * Get authenticated user
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function user(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id_token' => 'required|string',
            ]);

            if ($validator->fails()) {
                return $this->corsResponse(response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422));
            }

            $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
            
            if (!$firebaseUser) {
                return $this->corsResponse(response()->json([
                    'success' => false,
                    'message' => 'Invalid Firebase ID token',
                ], 401));
            }

            $user = User::where('firebase_uid', $firebaseUser['uid'])
                ->orWhere('email', $firebaseUser['email'])
                ->first();

            if (!$user) {
                return $this->corsResponse(response()->json([
                    'success' => false,
                    'message' => 'User not found',
                ], 404));
            }

            return $this->corsResponse(response()->json([
                'success' => true,
                'user' => $user,
            ], 200));
        } catch (\Exception $e) {
            return $this->corsResponse(response()->json([
                'success' => false,
                'message' => 'Failed to get user: ' . $e->getMessage(),
            ], 500));
        }
    }
}

