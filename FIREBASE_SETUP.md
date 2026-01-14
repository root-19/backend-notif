# Firebase Authentication Setup

This backend has been integrated with Firebase Authentication for login and registration.

## Installation

1. Install the required dependencies:
```bash
composer install
```

2. Run the migration to add the `firebase_uid` column to the users table:
```bash
php artisan migrate
```

3. Publish Sanctum configuration (if needed):
```bash
php artisan vendor:publish --provider="Laravel\Sanctum\SanctumServiceProvider"
```

## Configuration

The Firebase configuration is stored in `config/firebase.php`. You can also set these values in your `.env` file:

```env
FIREBASE_PROJECT_ID=linkod-28d14
FIREBASE_API_KEY=AIzaSyABIA-94mCDQO0cVAv6hTAg7KADtXF6U9I
FIREBASE_STORAGE_BUCKET=linkod-28d14.firebasestorage.app
FIREBASE_CREDENTIALS=google-services.json
FIREBASE_VERIFY_ID_TOKEN=true
```

The `google-services.json` file should be placed in the root of the `backend-app` directory.

## API Endpoints

### Register
**POST** `/api/firebase/register`

Request body (with email/password):
```json
{
    "name": "John Doe",
    "email": "john@example.com",
    "password": "password123",
    "password_confirmation": "password123"
}
```

Request body (with Firebase ID token):
```json
{
    "name": "John Doe",
    "email": "john@example.com",
    "password": "password123",
    "password_confirmation": "password123",
    "id_token": "firebase_id_token_here"
}
```

Response:
```json
{
    "success": true,
    "message": "User registered successfully",
    "user": {
        "id": 1,
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here"
    },
    "token": "sanctum_token_here"
}
```

### Login
**POST** `/api/firebase/login`

Request body (with email/password):
```json
{
    "email": "john@example.com",
    "password": "password123"
}
```

Request body (with Firebase ID token):
```json
{
    "id_token": "firebase_id_token_here"
}
```

Response:
```json
{
    "success": true,
    "message": "Login successful",
    "user": {
        "id": 1,
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here"
    },
    "token": "sanctum_token_here"
}
```

### Logout
**POST** `/api/firebase/logout`

Headers:
```
Authorization: Bearer {sanctum_token}
```

Response:
```json
{
    "success": true,
    "message": "Logged out successfully"
}
```

### Get Authenticated User
**GET** `/api/firebase/user`

Headers:
```
Authorization: Bearer {sanctum_token}
```

Response:
```json
{
    "success": true,
    "user": {
        "id": 1,
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here"
    }
}
```

## How It Works

1. **Registration**: 
   - If `id_token` is provided, it verifies the token with Firebase and creates a local user
   - If not, it creates a user in Firebase first, then creates a local user record
   - Both methods link the Firebase UID to the local user

2. **Login**:
   - If `id_token` is provided, it verifies the token and finds/creates the local user
   - If email/password is provided, it authenticates with Firebase, then finds/creates the local user
   - Returns a Sanctum token for subsequent API requests

3. **User Sync**: The system automatically syncs Firebase users with your local database, storing the Firebase UID for reference.

## Notes

- The Firebase service uses the Admin SDK when available (requires service account JSON)
- Falls back to REST API authentication when Admin SDK is not available
- All users are stored locally in your database with their Firebase UID
- Sanctum tokens are used for API authentication after Firebase login

