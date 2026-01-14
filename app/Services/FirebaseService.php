<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;
use Exception;

class FirebaseService
{
    protected $auth;
    protected $firestore;
    protected $projectId;
    protected $apiKey;

    public function __construct()
    {
        Log::info('FirebaseService: Starting initialization', [
            'timestamp' => now()->toIso8601String(),
        ]);

        // Try to load configuration from google-services.json first
        $googleServicesConfig = $this->loadGoogleServicesConfig();
        
        if ($googleServicesConfig) {
            $this->projectId = $googleServicesConfig['project_id'];
            $this->apiKey = $googleServicesConfig['api_key'];
            Log::info('FirebaseService: Loaded configuration from google-services.json', [
                'project_id' => $this->projectId,
                'has_api_key' => !empty($this->apiKey),
                'api_key_length' => strlen($this->apiKey ?? ''),
                'storage_bucket' => $googleServicesConfig['storage_bucket'] ?? null,
            ]);
        } else {
            // Fallback to config file
            $this->projectId = config('firebase.project_id');
            $this->apiKey = config('firebase.api_key');
            Log::info('FirebaseService: Using configuration from config file', [
                'project_id' => $this->projectId,
                'has_api_key' => !empty($this->apiKey),
            ]);
        }

        // Validate configuration
        if (empty($this->projectId)) {
            Log::error('FirebaseService: Project ID is missing', [
                'check' => 'Verify FIREBASE_PROJECT_ID in config or google-services.json',
            ]);
        }

        if (empty($this->apiKey)) {
            Log::error('FirebaseService: API Key is missing', [
                'check' => 'Verify FIREBASE_API_KEY in config or google-services.json',
            ]);
        }
        
        try {
            $credentialsPath = config('firebase.credentials');
            $credentialsExists = file_exists($credentialsPath);
            
            Log::info('FirebaseService: Checking Firestore credentials', [
                'credentials_path' => $credentialsPath,
                'credentials_exists' => $credentialsExists,
                'absolute_path' => $credentialsExists ? realpath($credentialsPath) : 'N/A',
            ]);
            
            if ($credentialsExists) {
                // Validate JSON file
                $credentialsContent = file_get_contents($credentialsPath);
                $credentialsJson = json_decode($credentialsContent, true);
                
                if (json_last_error() !== JSON_ERROR_NONE) {
                    Log::error('FirebaseService: Invalid JSON in credentials file', [
                        'path' => $credentialsPath,
                        'json_error' => json_last_error_msg(),
                    ]);
                    $this->auth = null;
                    $this->firestore = null;
                    return;
                }

                // Check required fields
                $requiredFields = ['type', 'project_id', 'private_key', 'client_email'];
                $missingFields = [];
                foreach ($requiredFields as $field) {
                    if (!isset($credentialsJson[$field])) {
                        $missingFields[] = $field;
                    }
                }

                if (!empty($missingFields)) {
                    Log::error('FirebaseService: Missing required fields in credentials file', [
                        'path' => $credentialsPath,
                        'missing_fields' => $missingFields,
                        'required_fields' => $requiredFields,
                    ]);
                    $this->auth = null;
                    $this->firestore = null;
                    return;
                }

                // Verify project_id matches
                if (isset($credentialsJson['project_id']) && $credentialsJson['project_id'] !== $this->projectId) {
                    Log::warning('FirebaseService: Project ID mismatch', [
                        'config_project_id' => $this->projectId,
                        'credentials_project_id' => $credentialsJson['project_id'],
                    ]);
                }

                Log::info('FirebaseService: Credentials file validated, initializing Admin SDK', [
                    'credentials_project_id' => $credentialsJson['project_id'] ?? 'N/A',
                    'client_email' => $credentialsJson['client_email'] ?? 'N/A',
                ]);

                try {
                    $factory = (new Factory)->withServiceAccount($credentialsPath);
                    
                    // Try to initialize Auth first (doesn't require gRPC)
                    try {
                        $this->auth = $factory->createAuth();
                        Log::info('FirebaseService: Auth initialized successfully', [
                            'auth_initialized' => $this->auth !== null,
                        ]);
                    } catch (\Exception $authException) {
                        Log::error('FirebaseService: Failed to initialize Auth', [
                            'error' => $authException->getMessage(),
                            'error_class' => get_class($authException),
                        ]);
                        $this->auth = null;
                    }
                    
                    // Try to initialize Firestore (requires gRPC extension)
                    try {
                        $this->firestore = $factory->createFirestore();
                        Log::info('FirebaseService: Firestore initialized successfully', [
                            'firestore_initialized' => $this->firestore !== null,
                        ]);
                    } catch (\Exception $firestoreException) {
                        Log::warning('FirebaseService: Failed to initialize Firestore', [
                            'error' => $firestoreException->getMessage(),
                            'error_class' => get_class($firestoreException),
                            'note' => 'Firestore requires gRPC extension. Auth can still work without it.',
                        ]);
                        $this->firestore = null;
                    }
                    
                    Log::info('FirebaseService: Admin SDK initialization complete', [
                        'auth_initialized' => $this->auth !== null,
                        'firestore_initialized' => $this->firestore !== null,
                        'project_id' => $this->projectId,
                        'status' => ($this->auth !== null || $this->firestore !== null) ? 'PARTIALLY_READY' : 'FAILED',
                    ]);
                } catch (\Exception $e) {
                    Log::error('FirebaseService: Failed to initialize Admin SDK', [
                        'error' => $e->getMessage(),
                        'error_class' => get_class($e),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    $this->auth = null;
                    $this->firestore = null;
                }
            } else {
                Log::warning('FirebaseService: Credentials file not found - Firestore will not be available', [
                    'path' => $credentialsPath,
                    'fallback' => 'Using REST API for Authentication only',
                    'firestore_status' => 'DISABLED',
                    'auth_status' => 'REST_API_ONLY',
                ]);
                // Fallback: Use REST API with API key
                $this->auth = null;
                $this->firestore = null;
            }
        } catch (Exception $e) {
            Log::error('FirebaseService: Exception during initialization', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $this->auth = null;
            $this->firestore = null;
        }

        // Final status log
        Log::info('FirebaseService: Initialization complete', [
            'project_id' => $this->projectId,
            'has_api_key' => !empty($this->apiKey),
            'auth_available' => $this->auth !== null,
            'firestore_available' => $this->firestore !== null,
            'status' => $this->firestore !== null ? 'FULLY_CONFIGURED' : 'PARTIALLY_CONFIGURED',
        ]);
    }

    /**
     * Load configuration from google-services.json file
     *
     * @return array|null
     */
    protected function loadGoogleServicesConfig(): ?array
    {
        try {
            $googleServicesPath = config('firebase.google_services_path', base_path('google-services.json'));
            
            if (!file_exists($googleServicesPath)) {
                Log::debug('FirebaseService: google-services.json not found', [
                    'path' => $googleServicesPath,
                ]);
                return null;
            }

            $content = file_get_contents($googleServicesPath);
            $config = json_decode($content, true);

            if (!$config || !isset($config['project_info']) || !isset($config['client'])) {
                Log::warning('FirebaseService: Invalid google-services.json format');
                return null;
            }

            $projectInfo = $config['project_info'];
            $apiKey = null;

            // Extract API key from first client
            if (isset($config['client'][0]['api_key'][0]['current_key'])) {
                $apiKey = $config['client'][0]['api_key'][0]['current_key'];
            }

            if (!$apiKey) {
                Log::warning('FirebaseService: API key not found in google-services.json');
                return null;
            }

            return [
                'project_id' => $projectInfo['project_id'] ?? null,
                'api_key' => $apiKey,
                'storage_bucket' => $projectInfo['storage_bucket'] ?? null,
                'project_number' => $projectInfo['project_number'] ?? null,
            ];
        } catch (Exception $e) {
            Log::error('FirebaseService: Failed to load google-services.json', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Get Firestore instance
     *
     * @return \Kreait\Firebase\Firestore\Firestore|null
     */
    public function getAuth()
    {
        return $this->auth;
    }

    public function getFirestore()
    {
        return $this->firestore;
    }

    /**
     * Get OAuth access token from service account for REST API
     *
     * @return string|null
     */
    public function getAccessToken(): ?string
    {
        try {
            $credentialsPath = config('firebase.credentials');
            if (!file_exists($credentialsPath)) {
                return null;
            }

            $credentials = json_decode(file_get_contents($credentialsPath), true);
            if (!$credentials || !isset($credentials['private_key']) || !isset($credentials['client_email'])) {
                return null;
            }

            // Use JWT to create access token
            $now = time();
            $jwt = [
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/cloud-platform https://www.googleapis.com/auth/datastore',
                'aud' => 'https://oauth2.googleapis.com/token',
                'exp' => $now + 3600,
                'iat' => $now,
            ];

            // Create JWT signature
            $header = base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $payload = base64_encode(json_encode($jwt));
            
            // Sign with private key
            $privateKey = openssl_pkey_get_private($credentials['private_key']);
            if (!$privateKey) {
                Log::error('FirebaseService: Failed to load private key');
                return null;
            }

            openssl_sign("$header.$payload", $signature, $privateKey, OPENSSL_ALGO_SHA256);
            openssl_free_key($privateKey);
            
            $jwtToken = "$header.$payload." . base64_encode($signature);

            // Exchange JWT for access token
            $response = Http::timeout(30)->asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwtToken,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return $data['access_token'] ?? null;
            }

            Log::error('FirebaseService: Failed to get access token', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('FirebaseService: Exception getting access token', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Get Firestore database
     *
     * @return \Google\Cloud\Firestore\FirestoreClient|null
     */
    public function getDatabase()
    {
        if (!$this->firestore) {
            Log::warning('FirebaseService: Firestore is not initialized', [
                'check_credentials_path' => config('firebase.credentials'),
                'credentials_exists' => file_exists(config('firebase.credentials')),
                'project_id' => $this->projectId,
            ]);
            return null;
        }
        
        try {
            $database = $this->firestore->database();
            Log::debug('FirebaseService: Firestore database retrieved successfully', [
                'database_type' => get_class($database),
            ]);
            return $database;
        } catch (Exception $e) {
            Log::error('FirebaseService: Failed to get Firestore database', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * Verify Firebase ID token
     *
     * @param string $idToken
     * @return array|null
     */
    public function verifyIdToken(string $idToken): ?array
    {
        try {
            // Try using Admin SDK first
            if ($this->auth) {
                $verifiedToken = $this->auth->verifyIdToken($idToken);
                return [
                    'uid' => $verifiedToken->claims()->get('sub'),
                    'email' => $verifiedToken->claims()->get('email'),
                    'email_verified' => $verifiedToken->claims()->get('email_verified', false),
                    'name' => $verifiedToken->claims()->get('name'),
                    'picture' => $verifiedToken->claims()->get('picture'),
                ];
            }

            // Fallback: Use REST API
            return $this->verifyIdTokenViaRestApi($idToken);
        } catch (Exception $e) {
            Log::error('Firebase ID token verification failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Verify ID token using Firebase REST API
     *
     * @param string $idToken
     * @return array|null
     */
    protected function verifyIdTokenViaRestApi(string $idToken): ?array
    {
        try {
            $response = Http::timeout(30)->get('https://www.googleapis.com/identitytoolkit/v3/relyingparty/getAccountInfo', [
                'key' => $this->apiKey,
                'idToken' => $idToken,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                
                if (isset($data['users']) && count($data['users']) > 0) {
                    $user = $data['users'][0];
                    return [
                        'uid' => $user['localId'] ?? null,
                        'email' => $user['email'] ?? null,
                        'email_verified' => $user['emailVerified'] ?? false,
                        'name' => $user['displayName'] ?? null,
                        'picture' => $user['photoUrl'] ?? null,
                    ];
                }
            }

            return null;
        } catch (Exception $e) {
            Log::error('Firebase REST API verification failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Create a new user in Firebase
     *
     * @param string $email
     * @param string $password
     * @param string|null $displayName
     * @return array|null
     */
    public function createUser(string $email, string $password, ?string $displayName = null): ?array
    {
        try {
            Log::info('FirebaseService: createUser called', [
                'email' => $email,
                'has_auth' => $this->auth !== null,
                'has_display_name' => !empty($displayName),
            ]);

            if ($this->auth) {
                try {
                    $userProperties = [
                        'email' => $email,
                        'password' => $password,
                    ];

                    if ($displayName) {
                        $userProperties['displayName'] = $displayName;
                    }

                    Log::info('FirebaseService: Attempting to create user via Admin SDK', [
                        'email' => $email,
                        'has_display_name' => !empty($displayName),
                    ]);

                    $user = $this->auth->createUser($userProperties);
                    
                    Log::info('FirebaseService: User created via Admin SDK', [
                        'uid' => $user->uid,
                        'email' => $user->email,
                    ]);
                    
                    return [
                        'uid' => $user->uid,
                        'email' => $user->email,
                        'email_verified' => $user->emailVerified,
                        'name' => $user->displayName,
                    ];
                } catch (\Kreait\Firebase\Exception\Auth\EmailExists $e) {
                    Log::warning('FirebaseService: User already exists in Firebase', [
                        'email' => $email,
                        'error' => $e->getMessage(),
                    ]);
                    throw $e; // Re-throw so caller can handle
                } catch (\Kreait\Firebase\Exception\AuthException $e) {
                    Log::error('FirebaseService: Auth exception during user creation', [
                        'email' => $email,
                        'error' => $e->getMessage(),
                        'error_code' => $e->getCode(),
                        'error_class' => get_class($e),
                    ]);
                    throw $e; // Re-throw so caller can handle
                } catch (\Exception $e) {
                    Log::error('FirebaseService: Exception during Admin SDK user creation', [
                        'email' => $email,
                        'error' => $e->getMessage(),
                        'error_class' => get_class($e),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    throw $e; // Re-throw so caller can handle
                }
            }

            // Fallback: Use REST API
            Log::info('FirebaseService: Using REST API fallback');
            return $this->createUserViaRestApi($email, $password, $displayName);
        } catch (Exception $e) {
            Log::error('Firebase user creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Create user using Firebase REST API
     *
     * @param string $email
     * @param string $password
     * @param string|null $displayName
     * @return array|null
     */
    protected function createUserViaRestApi(string $email, string $password, ?string $displayName = null): ?array
    {
        try {
            // Validate API key exists
            if (empty($this->apiKey)) {
                Log::error('Firebase REST API: API key is missing', [
                    'check' => 'Verify FIREBASE_API_KEY in config or google-services.json',
                ]);
                return null;
            }

            $payload = [
                'email' => $email,
                'password' => $password,
                'returnSecureToken' => true,
            ];

            if ($displayName) {
                $payload['displayName'] = $displayName;
            }

            $url = "https://identitytoolkit.googleapis.com/v1/accounts:signUp?key={$this->apiKey}";
            
            Log::info('Firebase REST API: Creating user', [
                'url' => str_replace($this->apiKey, substr($this->apiKey, 0, 10) . '...', $url), // Don't log full API key
                'email' => $email,
                'has_display_name' => !empty($displayName),
                'api_key_length' => strlen($this->apiKey),
            ]);

            $response = Http::timeout(30)->post($url, $payload);

            Log::info('Firebase REST API: Response received', [
                'status' => $response->status(),
                'successful' => $response->successful(),
                'body' => $response->body(),
            ]);

            if ($response->successful()) {
                $data = $response->json();
                
                // Validate response has required fields
                if (!isset($data['localId'])) {
                    Log::error('Firebase REST API: Response missing localId', [
                        'response_data' => $data,
                    ]);
                    return null;
                }
                
                Log::info('Firebase REST API: User created successfully', [
                    'uid' => $data['localId'] ?? null,
                    'email' => $data['email'] ?? null,
                ]);
                return [
                    'uid' => $data['localId'] ?? null,
                    'email' => $data['email'] ?? null,
                    'email_verified' => false,
                    'name' => $displayName,
                ];
            }

            // Log the error response with detailed information
            $errorData = $response->json();
            $errorMessage = $errorData['error']['message'] ?? 'Unknown error';
            $errorCode = $errorData['error']['code'] ?? $response->status();
            
            Log::error('Firebase REST API: User creation failed', [
                'status' => $response->status(),
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'error_data' => $errorData,
                'response_body' => $response->body(),
                'api_key_length' => strlen($this->apiKey ?? ''),
                'api_key_prefix' => substr($this->apiKey ?? '', 0, 10) . '...',
                'project_id' => $this->projectId,
            ]);

            // Provide helpful error message based on error code
            if ($errorMessage === 'CONFIGURATION_NOT_FOUND') {
                Log::error('Firebase REST API: CONFIGURATION_NOT_FOUND - This usually means:', [
                    'issue_1' => 'Firebase Authentication is not enabled in Firebase Console',
                    'issue_2' => 'API key is invalid or belongs to different project',
                    'issue_3' => 'API key does not have Identity Toolkit API enabled',
                    'solution' => [
                        '1. Go to Firebase Console > Project Settings > General',
                        '2. Enable Authentication > Sign-in method > Email/Password',
                        '3. Go to Google Cloud Console > APIs & Services > Enable Identity Toolkit API',
                        '4. Verify API key matches project_id: ' . $this->projectId,
                    ],
                ]);
            }

            return null;
        } catch (Exception $e) {
            Log::error('Firebase REST API user creation exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Sign in user with email and password
     *
     * @param string $email
     * @param string $password
     * @return array|null
     */
    public function signInWithEmailPassword(string $email, string $password): ?array
    {
        try {
            // Validate API key exists
            if (empty($this->apiKey)) {
                Log::error('Firebase REST API: API key is missing for sign in', [
                    'check' => 'Verify FIREBASE_API_KEY in config or google-services.json',
                ]);
                return null;
            }

            $url = "https://identitytoolkit.googleapis.com/v1/accounts:signInWithPassword?key={$this->apiKey}";
            
            Log::info('Firebase REST API: Signing in user', [
                'email' => $email,
                'url' => str_replace($this->apiKey, substr($this->apiKey, 0, 10) . '...', $url),
            ]);

            $response = Http::timeout(30)->post($url, [
                'email' => $email,
                'password' => $password,
                'returnSecureToken' => true,
            ]);

            Log::info('Firebase REST API: Sign in response', [
                'status' => $response->status(),
                'successful' => $response->successful(),
                'body' => $response->body(),
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'idToken' => $data['idToken'] ?? null,
                    'uid' => $data['localId'] ?? null,
                    'email' => $data['email'] ?? null,
                    'refreshToken' => $data['refreshToken'] ?? null,
                ];
            }

            // Log error details
            $errorData = $response->json();
            $errorMessage = $errorData['error']['message'] ?? 'Unknown error';
            $errorCode = $errorData['error']['code'] ?? $response->status();
            
            Log::error('Firebase REST API: Sign in failed', [
                'status' => $response->status(),
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'error_data' => $errorData,
                'email' => $email,
            ]);

            return null;
        } catch (Exception $e) {
            Log::error('Firebase sign in exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'email' => $email,
            ]);
            return null;
        }
    }
}

