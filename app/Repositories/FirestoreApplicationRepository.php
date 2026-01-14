<?php

namespace App\Repositories;

use App\Services\FirebaseService;
use Illuminate\Support\Facades\Log;
use Exception;

class FirestoreApplicationRepository
{
    protected $firebaseService;
    protected $collection = 'application';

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
     * Create or update application in Firestore
     *
     * @param array $appData
     * @return array|null
     */
    public function createOrUpdate(array $appData): ?array
    {
        try {
            $database = $this->getDatabase();
            
            if ($database) {
                return $this->createViaFirestore($appData);
            } else {
                return $this->createViaRestApi($appData);
            }
        } catch (\Exception $e) {
            Log::error('FirestoreApplicationRepository: Failed to create/update application', [
                'error' => $e->getMessage(),
                'app_data' => $appData,
            ]);
            throw $e;
        }
    }

    /**
     * Create application via Firestore Admin SDK
     *
     * @param array $appData
     * @return array|null
     */
    protected function createViaFirestore(array $appData): ?array
    {
        try {
            $database = $this->getDatabase();
            
            if (!$database) {
                throw new Exception('Firestore database not initialized');
            }

            $packageName = $appData['package'] ?? $appData['packageName'] ?? null;
            if (!$packageName) {
                throw new Exception('Package name is required');
            }

            // Use package name as document ID
            $documentRef = $database->collection($this->collection)->document($packageName);

            $documentData = [
                'name' => $appData['name'] ?? null,
                'package' => $packageName,
                'packageName' => $packageName,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ];

            // Add optional fields
            if (isset($appData['version'])) {
                $documentData['version'] = $appData['version'];
            }
            if (isset($appData['icon'])) {
                $documentData['icon'] = $appData['icon'];
            }
            if (isset($appData['userId'])) {
                $documentData['user_id'] = $appData['userId'];
            }
            if (isset($appData['notificationEnabled'])) {
                $documentData['notification_enabled'] = $appData['notificationEnabled'];
                $documentData['selected'] = $appData['notificationEnabled']; // Also save as 'selected' for compatibility
            }

            Log::info('FirestoreApplicationRepository: Creating/updating application', [
                'package' => $packageName,
                'name' => $documentData['name'],
                'collection' => $this->collection,
            ]);

            // Use merge to update if exists, create if not
            $documentRef->set($documentData, ['merge' => true]);

            Log::info('FirestoreApplicationRepository: Application saved successfully', [
                'package' => $packageName,
                'document_id' => $packageName,
            ]);

            return array_merge($appData, [
                'package' => $packageName,
                'packageName' => $packageName,
                'created_at' => $documentData['created_at'],
                'updated_at' => $documentData['updated_at'],
            ]);
        } catch (\Exception $e) {
            Log::error('FirestoreApplicationRepository: Exception in Firestore creation', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Create application via Firestore REST API (fallback)
     *
     * @param array $appData
     * @return array|null
     */
    protected function createViaRestApi(array $appData): ?array
    {
        try {
            $packageName = $appData['package'] ?? $appData['packageName'] ?? null;
            
            if (!$packageName) {
                Log::error('FirestoreApplicationRepository: Package name is missing for REST API', [
                    'appData_keys' => array_keys($appData),
                ]);
                throw new Exception('Package name is required');
            }

            // Get project ID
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
                    'name' => $appData['name'] ?? null,
                    'package' => $packageName,
                    'packageName' => $packageName,
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                    'version' => $appData['version'] ?? null,
                    'icon' => $appData['icon'] ?? null,
                    'user_id' => $appData['userId'] ?? null,
                    'notification_enabled' => $appData['notificationEnabled'] ?? false,
                    'selected' => $appData['notificationEnabled'] ?? false,
                ]),
            ];

            $url = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/{$this->collection}/{$packageName}";

            Log::info('FirestoreApplicationRepository: Creating application via REST API', [
                'url' => $url,
                'package' => $packageName,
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
                Log::info('FirestoreApplicationRepository: Application created via REST API', [
                    'package' => $packageName,
                    'response' => $responseData,
                ]);

                return array_merge($appData, [
                    'package' => $packageName,
                    'packageName' => $packageName,
                    'created_at' => $documentData['fields']['created_at']['stringValue'] ?? now()->toIso8601String(),
                    'updated_at' => $documentData['fields']['updated_at']['stringValue'] ?? now()->toIso8601String(),
                ]);
            }

            Log::error('FirestoreApplicationRepository: REST API creation failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'package' => $packageName,
            ]);

            throw new Exception('Failed to create application in Firestore via REST API: ' . $response->body());
        } catch (\Exception $e) {
            Log::error('FirestoreApplicationRepository: Exception in REST API creation', [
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
            } elseif (is_array($value)) {
                $fields[$key] = ['arrayValue' => ['values' => array_map(function($item) {
                    if (is_string($item)) {
                        return ['stringValue' => $item];
                    } elseif (is_int($item)) {
                        return ['integerValue' => (string)$item];
                    } elseif (is_bool($item)) {
                        return ['booleanValue' => $item];
                    }
                    return ['stringValue' => (string)$item];
                }, $value)]];
            } else {
                $fields[$key] = ['stringValue' => (string)$value];
            }
        }
        return $fields;
    }

    /**
     * Get all applications
     *
     * @return array
     */
    public function getAll(): array
    {
        try {
            $database = $this->getDatabase();
            
            if (!$database) {
                Log::warning('FirestoreApplicationRepository: Database not initialized, returning empty array');
                return [];
            }

            $collectionRef = $database->collection($this->collection);
            $documents = $collectionRef->documents();

            $apps = [];
            foreach ($documents as $document) {
                if ($document->exists()) {
                    $data = $document->data();
                    $apps[] = array_merge($data, [
                        'id' => $document->id(),
                    ]);
                }
            }

            return $apps;
        } catch (\Exception $e) {
            Log::error('FirestoreApplicationRepository: Failed to get applications', [
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }
}

