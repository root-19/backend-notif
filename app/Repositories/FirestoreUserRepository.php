<?php

namespace App\Repositories;

use App\Services\FirebaseService;
use Illuminate\Support\Facades\Log;
use Exception;

class FirestoreUserRepository
{
    protected $firebaseService;
    protected $collection = 'users';

    public function __construct(FirebaseService $firebaseService)
    {
        $this->firebaseService = $firebaseService;
    }

    /**
     * Get Firestore database
     *
     * @return \Google\Cloud\Firestore\FirestoreClient|null
     */
    protected function getDatabase()
    {
        return $this->firebaseService->getDatabase();
    }

    /**
     * Create user via Firestore REST API (fallback when gRPC is not available)
     *
     * @param array $userData
     * @return array|null
     */
    protected function createViaRestApi(array $userData): ?array
    {
        try {
            $uid = $userData['firebase_uid'] ?? $userData['uid'] ?? null;
            
            if (!$uid) {
                Log::error('FirestoreUserRepository: Firebase UID is missing for REST API', [
                    'userData_keys' => array_keys($userData),
                ]);
                throw new Exception('Firebase UID is required');
            }

            // Get project ID from service account (more reliable)
            $credentialsPath = config('firebase.credentials');
            $projectId = config('firebase.project_id');
            
            if (file_exists($credentialsPath)) {
                $credentials = json_decode(file_get_contents($credentialsPath), true);
                if (isset($credentials['project_id'])) {
                    $projectId = $credentials['project_id'];
                }
            }
            
            if (!$projectId) {
                throw new Exception('Firebase project_id is not configured');
            }

            // Get access token
            $accessToken = $this->firebaseService->getAccessToken();
            if (!$accessToken) {
                throw new Exception('Failed to get OAuth access token for Firestore REST API');
            }

            $documentData = [
                'fields' => $this->convertToFirestoreFields([
                    'firebase_uid' => $uid,
                    'name' => $userData['name'] ?? null,
                    'email' => $userData['email'] ?? null,
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                    'role' => $userData['role'] ?? 'user',
                    'password' => $userData['password'] ?? null, // Hashed password (if provided)
                ]),
            ];

            // Add optional fields
            if (isset($userData['email_verified'])) {
                $documentData['fields']['email_verified'] = ['booleanValue' => (bool)$userData['email_verified']];
            }
            if (isset($userData['picture'])) {
                $documentData['fields']['picture'] = ['stringValue' => $userData['picture']];
            }

            $url = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/{$this->collection}/{$uid}";

            Log::info('FirestoreUserRepository: Creating user via REST API', [
                'url' => $url,
                'uid' => $uid,
                'has_access_token' => !empty($accessToken),
            ]);

            $response = \Illuminate\Support\Facades\Http::timeout(30)
                ->withHeaders([
                    'Authorization' => "Bearer {$accessToken}",
                    'Content-Type' => 'application/json',
                ])
                ->patch($url, $documentData);

            if ($response->successful()) {
                $responseData = $response->json();
                Log::info('FirestoreUserRepository: User created via REST API', [
                    'uid' => $uid,
                    'response' => $responseData,
                ]);

                return array_merge($userData, [
                    'firebase_uid' => $uid,
                    'created_at' => $documentData['fields']['created_at']['stringValue'] ?? now()->toIso8601String(),
                    'updated_at' => $documentData['fields']['updated_at']['stringValue'] ?? now()->toIso8601String(),
                ]);
            }

            Log::error('FirestoreUserRepository: REST API creation failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'uid' => $uid,
            ]);

            throw new Exception('Failed to create user in Firestore via REST API: ' . $response->body());
        } catch (\Exception $e) {
            Log::error('FirestoreUserRepository: Exception in REST API creation', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Convert array to Firestore REST API field format
     *
     * @param array $data
     * @return array
     */
    protected function convertToFirestoreFields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                $fields[$key] = ['nullValue' => null];
            } elseif (is_bool($value)) {
                $fields[$key] = ['booleanValue' => $value];
            } elseif (is_int($value)) {
                $fields[$key] = ['integerValue' => (string)$value];
            } elseif (is_float($value)) {
                $fields[$key] = ['doubleValue' => $value];
            } else {
                $fields[$key] = ['stringValue' => (string)$value];
            }
        }
        return $fields;
    }

    /**
     * Find user by Firebase UID
     *
     * @param string $uid
     * @return array|null
     */
    public function findByUid(string $uid): ?array
    {
        try {
            $database = $this->getDatabase();
            if (!$database) {
                return null;
            }

            $documentRef = $database->collection($this->collection)->document($uid);
            $snapshot = $documentRef->snapshot();

            if ($snapshot->exists()) {
                $data = $snapshot->data();
                $data['id'] = $snapshot->id();
                return $data;
            }

            return null;
        } catch (Exception $e) {
            Log::error('Firestore find by UID failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Find user by email
     *
     * @param string $email
     * @return array|null
     */
    public function findByEmail(string $email): ?array
    {
        try {
            $database = $this->getDatabase();
            if (!$database) {
                return null;
            }

            $query = $database->collection($this->collection)
                ->where('email', '=', $email)
                ->limit(1);

            $documents = $query->documents();
            
            foreach ($documents as $document) {
                if ($document->exists()) {
                    $data = $document->data();
                    $data['id'] = $document->id();
                    return $data;
                }
            }

            return null;
        } catch (Exception $e) {
            Log::error('Firestore find by email failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Check if email exists
     *
     * @param string $email
     * @return bool
     */
    public function emailExists(string $email): bool
    {
        return $this->findByEmail($email) !== null;
    }

    /**
     * Create a new user in Firestore
     *
     * @param array $userData
     * @return array|null
     */
    public function create(array $userData): ?array
    {
        try {
            Log::info('FirestoreUserRepository: Starting user creation', [
                'has_firebase_service' => $this->firebaseService !== null,
            ]);
            
            $database = $this->getDatabase();
            
            // If gRPC Firestore is not available, use REST API
            if (!$database) {
                Log::info('FirestoreUserRepository: Using REST API fallback (gRPC not available)');
                return $this->createViaRestApi($userData);
            }

            $uid = $userData['firebase_uid'] ?? $userData['uid'] ?? null;
            
            if (!$uid) {
                Log::error('FirestoreUserRepository: Firebase UID is missing', [
                    'userData_keys' => array_keys($userData),
                ]);
                throw new Exception('Firebase UID is required');
            }

            $userData['created_at'] = now()->toIso8601String();
            $userData['updated_at'] = now()->toIso8601String();

            // Ensure all fields are included
            $documentData = [
                'firebase_uid' => $uid,
                'name' => $userData['name'] ?? null,
                'email' => $userData['email'] ?? null,
                'created_at' => $userData['created_at'],
                'updated_at' => $userData['updated_at'],
                'role' => $userData['role'] ?? 'user',
            ];

            // Add password if provided (should be hashed)
            if (isset($userData['password'])) {
                $documentData['password'] = $userData['password'];
            }

            // Add any additional fields
            if (isset($userData['email_verified'])) {
                $documentData['email_verified'] = $userData['email_verified'];
            }
            if (isset($userData['picture'])) {
                $documentData['picture'] = $userData['picture'];
            }

            Log::info('FirestoreUserRepository: Creating user document', [
                'uid' => $uid,
                'name' => $documentData['name'] ?? 'NULL',
                'email' => $documentData['email'] ?? 'N/A',
                'collection' => $this->collection,
                'database_type' => get_class($database),
                'all_fields' => array_keys($documentData),
                'document_data' => $documentData,
            ]);

            // Set timeout for Firestore operation
            set_time_limit(30);
            
            $documentRef = $database->collection($this->collection)->document($uid);
            $documentRef->set($documentData);

            // Try to verify the document was saved correctly (optional - don't fail if this fails)
            $savedData = null;
            try {
                $snapshot = $documentRef->snapshot();
                $savedData = $snapshot->exists() ? $snapshot->data() : null;
            } catch (\Exception $verifyException) {
                Log::warning('FirestoreUserRepository: Could not verify document after creation', [
                    'error' => $verifyException->getMessage(),
                    'note' => 'Document was created but verification failed',
                ]);
            }

            Log::info('FirestoreUserRepository: User document created successfully', [
                'uid' => $uid,
                'name' => $savedData['name'] ?? ($documentData['name'] ?? 'NOT_SAVED'),
                'email' => $savedData['email'] ?? ($documentData['email'] ?? 'N/A'),
                'collection' => $this->collection,
                'saved_fields' => $savedData ? array_keys($savedData) : array_keys($documentData),
                'verification' => $savedData ? 'VERIFIED' : 'CREATED_BUT_NOT_VERIFIED',
            ]);

            // Return the document data with ID
            $documentData['id'] = $uid;
            return $documentData;
        } catch (\Google\Cloud\Core\Exception\ServiceException $e) {
            Log::error('FirestoreUserRepository: Google Cloud Service Exception', [
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
                'status' => method_exists($e, 'getStatus') ? $e->getStatus() : 'N/A',
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        } catch (Exception $e) {
            Log::error('FirestoreUserRepository: User creation failed', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'userData_keys' => array_keys($userData),
            ]);
            throw $e;
        }
    }

    /**
     * Update user in Firestore
     *
     * @param string $uid
     * @param array $userData
     * @return array|null
     */
    public function update(string $uid, array $userData): ?array
    {
        try {
            $database = $this->getDatabase();
            
            // If gRPC Firestore is not available, use REST API
            if (!$database) {
                Log::info('FirestoreUserRepository: Using REST API fallback for update (gRPC not available)');
                return $this->updateViaRestApi($uid, $userData);
            }

            $userData['updated_at'] = now()->toIso8601String();

            $documentRef = $database->collection($this->collection)->document($uid);
            $documentRef->update($userData);

            return $this->findByUid($uid);
        } catch (Exception $e) {
            Log::error('Firestore user update failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Update user via Firestore REST API (fallback when gRPC is not available)
     *
     * @param string $uid
     * @param array $userData
     * @return array|null
     */
    protected function updateViaRestApi(string $uid, array $userData): ?array
    {
        try {
            $projectId = config('firebase.project_id');
            
            // Get project ID from service account (more reliable)
            $credentialsPath = config('firebase.credentials');
            if (file_exists($credentialsPath)) {
                $credentials = json_decode(file_get_contents($credentialsPath), true);
                if (isset($credentials['project_id'])) {
                    $projectId = $credentials['project_id'];
                }
            }
            
            if (!$projectId) {
                throw new Exception('Firebase project_id is not configured');
            }

            // Get access token
            $accessToken = $this->firebaseService->getAccessToken();
            if (!$accessToken) {
                throw new Exception('Failed to get OAuth access token for Firestore REST API');
            }

            // Get existing document first to merge with updates
            $url = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/{$this->collection}/{$uid}";
            
            // Prepare update fields
            $updateFields = [];
            foreach ($userData as $key => $value) {
                if ($value === null) {
                    $updateFields[$key] = ['nullValue' => null];
                } elseif (is_bool($value)) {
                    $updateFields[$key] = ['booleanValue' => $value];
                } elseif (is_int($value)) {
                    $updateFields[$key] = ['integerValue' => (string)$value];
                } elseif (is_float($value)) {
                    $updateFields[$key] = ['doubleValue' => $value];
                } else {
                    $updateFields[$key] = ['stringValue' => (string)$value];
                }
            }
            
            // Always update updated_at
            $updateFields['updated_at'] = ['stringValue' => now()->toIso8601String()];

            $updateData = [
                'fields' => $updateFields,
            ];

            Log::info('FirestoreUserRepository: Updating user via REST API', [
                'url' => $url,
                'uid' => $uid,
                'fields' => array_keys($updateFields),
            ]);

            $response = \Illuminate\Support\Facades\Http::timeout(30)
                ->withHeaders([
                    'Authorization' => "Bearer {$accessToken}",
                    'Content-Type' => 'application/json',
                ])
                ->patch($url, $updateData);

            if ($response->successful()) {
                $responseData = $response->json();
                Log::info('FirestoreUserRepository: User updated via REST API', [
                    'uid' => $uid,
                ]);

                return array_merge($userData, [
                    'firebase_uid' => $uid,
                    'updated_at' => $updateFields['updated_at']['stringValue'],
                ]);
            }

            Log::error('FirestoreUserRepository: REST API update failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'uid' => $uid,
            ]);

            throw new Exception('Failed to update user in Firestore via REST API: ' . $response->body());
        } catch (\Exception $e) {
            Log::error('FirestoreUserRepository: Exception in REST API update', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Find or create user
     *
     * @param array $userData
     * @return array
     */
    public function findOrCreate(array $userData): array
    {
        $uid = $userData['firebase_uid'] ?? $userData['uid'] ?? null;
        
        if ($uid) {
            $user = $this->findByUid($uid);
            if ($user) {
                return $user;
            }
        }

        if (isset($userData['email'])) {
            $user = $this->findByEmail($userData['email']);
            if ($user) {
                // Update with Firebase UID if not set
                if ($uid && !isset($user['firebase_uid'])) {
                    return $this->update($user['id'], ['firebase_uid' => $uid]);
                }
                return $user;
            }
        }

        return $this->create($userData);
    }
}

