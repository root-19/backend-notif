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
        $this->firebaseService         = $firebaseService;
        $this->firestoreUserRepository = $firestoreUserRepository;
    }

    private function cors($response)
    {
        return $response
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
    }

    // -------------------------------------------------------------------------
    // REGISTER
    // -------------------------------------------------------------------------
    public function register(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->cors(response('', 200));
        }

        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|email|max:255',
            'password' => 'required|string|min:8',
            'name'     => 'required|string|max:255',
            'id_token' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->cors(response()->json(['success' => false, 'errors' => $validator->errors()], 422));
        }

        try {
            // Fast duplicate-email check against local DB (no network call)
            if (User::where('email', $request->email)->exists()) {
                return $this->cors(response()->json(['success' => false, 'message' => 'Email already registered'], 422));
            }

            if ($request->filled('id_token')) {
                return $this->registerViaIdToken($request);
            }

            return $this->registerViaEmailPassword($request);

        } catch (\Exception $e) {
            Log::error('Register failed', ['error' => $e->getMessage(), 'email' => $request->email]);
            return $this->cors(response()->json(['success' => false, 'message' => 'Registration failed: ' . $e->getMessage()], 500));
        }
    }

    private function registerViaIdToken(Request $request)
    {
        $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
        if (!$firebaseUser) {
            return $this->cors(response()->json(['success' => false, 'message' => 'Invalid Firebase ID token'], 401));
        }

        $user = User::where('firebase_uid', $firebaseUser['uid'])
            ->orWhere('email', $firebaseUser['email'])
            ->first();

        if ($user) {
            return $this->cors(response()->json(['success' => true, 'message' => 'User already registered', 'user' => $user]));
        }

        $user = User::create([
            'name'         => $firebaseUser['name'] ?? $request->name,
            'email'        => $firebaseUser['email'],
            'firebase_uid' => $firebaseUser['uid'],
            'password'     => Hash::make($request->password ?? 'firebase-auth'),
        ]);

        // Sync to Firestore asynchronously — don't block the response
        $this->syncToFirestoreAsync([
            'firebase_uid' => $firebaseUser['uid'],
            'name'         => $user->name,
            'email'        => $firebaseUser['email'],
            'role'         => 'user',
        ]);

        return $this->cors(response()->json(['success' => true, 'message' => 'User registered successfully', 'user' => $user], 201));
    }

    private function registerViaEmailPassword(Request $request)
    {
        // Sanitize name: if it looks like an email, extract the local part
        $userName = trim($request->name);
        if (empty($userName) || strtolower($userName) === strtolower($request->email)) {
            $userName = ucfirst(explode('@', $request->email)[0]);
        }

        // Create in Firebase Auth (1 network call)
        $firebaseUser = $this->firebaseService->createUser($request->email, $request->password, $userName);

        if (!$firebaseUser || empty($firebaseUser['uid'])) {
            return $this->cors(response()->json(['success' => false, 'message' => 'Failed to create user in Firebase'], 500));
        }

        // Save to Laravel DB
        $user = User::create([
            'name'         => $userName,
            'email'        => $request->email,
            'firebase_uid' => $firebaseUser['uid'],
            'password'     => Hash::make($request->password),
        ]);

        // Sync to Firestore — fire and forget (don't block response)
        $this->syncToFirestoreAsync([
            'firebase_uid' => $firebaseUser['uid'],
            'name'         => $userName,
            'email'        => $request->email,
            'role'         => 'user',
            'password'     => Hash::make($request->password),
        ]);

        return $this->cors(response()->json(['success' => true, 'message' => 'User registered successfully', 'user' => $user], 201));
    }

    // -------------------------------------------------------------------------
    // LOGIN
    // -------------------------------------------------------------------------
    public function login(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->cors(response('', 200));
        }

        $validator = Validator::make($request->all(), [
            'email'    => 'required_without:id_token|string|email',
            'password' => 'required_without:id_token|string',
            'id_token' => 'required_without:email|string',
        ]);

        if ($validator->fails()) {
            return $this->cors(response()->json(['success' => false, 'errors' => $validator->errors()], 422));
        }

        try {
            if ($request->filled('id_token')) {
                return $this->loginViaIdToken($request);
            }

            return $this->loginViaEmailPassword($request);

        } catch (\Exception $e) {
            Log::error('Login failed', ['error' => $e->getMessage(), 'email' => $request->email ?? null]);
            return $this->cors(response()->json(['success' => false, 'message' => 'Login failed: ' . $e->getMessage()], 500));
        }
    }

    private function loginViaIdToken(Request $request)
    {
        $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
        if (!$firebaseUser) {
            return $this->cors(response()->json(['success' => false, 'message' => 'Invalid Firebase ID token'], 401));
        }

        $user = User::firstOrCreate(
            ['firebase_uid' => $firebaseUser['uid']],
            ['email' => $firebaseUser['email'], 'name' => $firebaseUser['name'] ?? 'User', 'password' => Hash::make('firebase-auth')]
        );

        // Only sync to Firestore if this was a newly created record
        if ($user->wasRecentlyCreated) {
            $this->syncToFirestoreAsync(['firebase_uid' => $firebaseUser['uid'], 'name' => $user->name, 'email' => $user->email]);
        }

        return $this->cors(response()->json(['success' => true, 'message' => 'Login successful', 'user' => $user]));
    }

    private function loginViaEmailPassword(Request $request)
    {
        // Attempt Firebase REST sign-in (1 network call)
        $firebaseAuth = $this->firebaseService->signInWithEmailPassword($request->email, $request->password);

        if ($firebaseAuth) {
            // Firebase sign-in succeeded — uid and email come directly from the response.
            // NO second verifyIdToken call needed.
            $user = User::firstOrCreate(
                ['firebase_uid' => $firebaseAuth['uid']],
                ['email' => $request->email, 'name' => $request->email, 'password' => Hash::make($request->password)]
            );

            // Only sync Firestore if brand-new record
            if ($user->wasRecentlyCreated) {
                $this->syncToFirestoreAsync(['firebase_uid' => $firebaseAuth['uid'], 'name' => $user->name, 'email' => $request->email, 'role' => 'user']);
            }

            return $this->cors(response()->json([
                'success'       => true,
                'message'       => 'Login successful',
                'user'          => $user,
                'id_token'      => $firebaseAuth['idToken'],
                'refresh_token' => $firebaseAuth['refreshToken'] ?? null,
            ]));
        }

        // Firebase REST failed — fall back to Laravel DB + Firebase Admin SDK verification
        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return $this->cors(response()->json(['success' => false, 'message' => 'Invalid credentials'], 401));
        }

        // Verify Firebase UID still exists (Admin SDK — no extra HTTP call, uses gRPC)
        $idToken = null;
        if ($user->firebase_uid) {
            $auth = $this->firebaseService->getAuth();
            if ($auth) {
                try {
                    $auth->getUser($user->firebase_uid); // throws if not found
                    $customToken = $auth->createCustomToken($user->firebase_uid);
                    try {
                        $idToken = $customToken->toString();
                    } catch (\Exception $e) {
                        $idToken = 'custom-token-' . base64_encode($user->firebase_uid);
                    }
                } catch (\Exception $e) {
                    Log::warning('Login: Firebase user not found for uid', ['uid' => $user->firebase_uid]);
                    return $this->cors(response()->json(['success' => false, 'message' => 'Invalid credentials'], 401));
                }
            }
        }

        return $this->cors(response()->json([
            'success'  => true,
            'message'  => 'Login successful',
            'user'     => $user,
            'id_token' => $idToken ?? 'fallback-token-' . base64_encode($user->firebase_uid . '-' . time()),
        ]));
    }

    // -------------------------------------------------------------------------
    // LOGOUT
    // -------------------------------------------------------------------------
    public function logout(Request $request)
    {
        try {
            if ($request->filled('id_token')) {
                $firebaseUser = $this->firebaseService->verifyIdToken($request->id_token);
                if ($firebaseUser) {
                    $auth = $this->firebaseService->getAuth();
                    if ($auth) {
                        $auth->revokeRefreshTokens($firebaseUser['uid']);
                    }
                }
            }
            return $this->cors(response()->json(['success' => true, 'message' => 'Logged out successfully']));
        } catch (\Exception $e) {
            return $this->cors(response()->json(['success' => true, 'message' => 'Logged out']));
        }
    }

    // -------------------------------------------------------------------------
    // GET USER
    // -------------------------------------------------------------------------
    public function user(Request $request)
    {
        try {
            $idToken = $request->bearerToken() ?? $request->input('id_token');
            if (!$idToken) {
                return $this->cors(response()->json(['success' => false, 'message' => 'No token provided'], 401));
            }

            $firebaseUser = $this->firebaseService->verifyIdToken($idToken);
            if (!$firebaseUser) {
                return $this->cors(response()->json(['success' => false, 'message' => 'Invalid token'], 401));
            }

            $user = User::where('firebase_uid', $firebaseUser['uid'])->first();
            if (!$user) {
                return $this->cors(response()->json(['success' => false, 'message' => 'User not found'], 404));
            }

            return $this->cors(response()->json(['success' => true, 'user' => $user]));
        } catch (\Exception $e) {
            return $this->cors(response()->json(['success' => false, 'message' => 'Failed to get user: ' . $e->getMessage()], 500));
        }
    }

    // -------------------------------------------------------------------------
    // HELPERS
    // -------------------------------------------------------------------------

    /**
     * Fire-and-forget Firestore sync.
     * Runs after the response is sent so it never blocks login/register latency.
     */
    private function syncToFirestoreAsync(array $data): void
    {
        // Register a terminating callback — runs after response is delivered to client
        app()->terminating(function () use ($data) {
            try {
                $this->firestoreUserRepository->findOrCreate($data);
            } catch (\Exception $e) {
                Log::warning('Firestore sync failed (non-blocking)', ['error' => $e->getMessage(), 'uid' => $data['firebase_uid'] ?? null]);
            }
        });
    }
}  