# Firebase Firestore API Setup

Ang backend ay naka-configure na para gamitin ang **Firebase Firestore** bilang database at **Firebase Authentication** para sa login at register. Ito ay isang **Laravel API** na pure API-based.

## Installation

1. Install dependencies:
```bash
cd backend-app
composer install
```

2. **Hindi na kailangan ng migration** dahil Firestore ang ginagamit na database, hindi Laravel database.

## Configuration

Ang Firebase configuration ay nasa `config/firebase.php`. Pwede mo ring i-set sa `.env` file:

```env
FIREBASE_PROJECT_ID=linkod-28d14
FIREBASE_API_KEY=AIzaSyABIA-94mCDQO0cVAv6hTAg7KADtXF6U9I
FIREBASE_STORAGE_BUCKET=linkod-28d14.firebasestorage.app
FIREBASE_CREDENTIALS=google-services.json
FIREBASE_VERIFY_ID_TOKEN=true
```

Ang `google-services.json` file ay dapat nasa root ng `backend-app` directory.

**Important:** Para sa Firestore, kailangan mo ng **Firebase Service Account JSON file**. I-download mo ito sa Firebase Console:
1. Pumunta sa Firebase Console > Project Settings > Service Accounts
2. Click "Generate new private key"
3. I-save bilang `firebase-service-account.json` sa root ng backend-app
4. I-update ang `FIREBASE_CREDENTIALS` sa `.env` o `config/firebase.php`

## API Endpoints

Lahat ng endpoints ay nasa `/api/firebase/*`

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
        "id": "firebase_uid_here",
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here",
        "email_verified": false,
        "created_at": "2025-12-17T05:00:00Z",
        "updated_at": "2025-12-17T05:00:00Z"
    }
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
        "id": "firebase_uid_here",
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here",
        "email_verified": false
    },
    "id_token": "firebase_id_token_here",
    "refresh_token": "refresh_token_here"
}
```

### Logout
**POST** `/api/firebase/logout`

Request body (optional):
```json
{
    "id_token": "firebase_id_token_here"
}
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

Query parameters:
```
id_token=firebase_id_token_here
```

Response:
```json
{
    "success": true,
    "user": {
        "id": "firebase_uid_here",
        "name": "John Doe",
        "email": "john@example.com",
        "firebase_uid": "firebase_uid_here",
        "email_verified": false
    }
}
```

## How It Works

1. **Database:** Lahat ng user data ay naka-store sa **Firestore** (hindi sa Laravel database)
2. **Authentication:** Gumagamit ng **Firebase Authentication** para sa login/register
3. **Storage:** User documents ay naka-store sa Firestore collection na `users`
4. **Document ID:** Ang Firebase UID ang ginagamit bilang document ID sa Firestore

## Firestore Structure

```
users/
  {firebase_uid}/
    name: "John Doe"
    email: "john@example.com"
    firebase_uid: "firebase_uid_here"
    email_verified: false
    picture: "https://..."
    created_at: "2025-12-17T05:00:00Z"
    updated_at: "2025-12-17T05:00:00Z"
```

## Notes

- **Pure API:** Walang session-based authentication, lahat ay API-based
- **Firebase ID Tokens:** Ang client ay dapat mag-send ng Firebase ID token para sa authenticated requests
- **No Laravel Database:** Hindi na kailangan ng Laravel migrations dahil Firestore ang database
- **Service Account Required:** Kailangan ng Firebase Service Account JSON file para sa Firestore operations

## Testing

Pwede mong i-test ang API gamit ang Postman o curl:

```bash
# Register
curl -X POST http://localhost:8000/api/firebase/register \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Test User",
    "email": "test@example.com",
    "password": "password123",
    "password_confirmation": "password123"
  }'

# Login
curl -X POST http://localhost:8000/api/firebase/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "test@example.com",
    "password": "password123"
  }'
```

