# Fix: Walang Users Collection sa Firestore

## Problem
Walang "users" collection sa Firestore database kahit na nagre-register na ng users.

## Root Cause
Ang Firestore collection ay **hindi automatic na lumalabas** hanggang sa may first document na ma-create. Kung ang Firestore creation ay nagfa-fail, walang collection na lalabas.

## Solution Steps

### Step 1: Verify Firestore Connection
Test kung ang Firestore ay properly initialized:

```bash
# Test endpoint
curl http://192.168.1.16:8000/api/firebase/test-firestore
```

O buksan sa browser: `http://192.168.1.16:8000/api/firebase/test-firestore`

Expected response kung OK:
```json
{
  "success": true,
  "firestore_initialized": true,
  "test_write": "success",
  "credentials_path": "/path/to/firebase-service-account.json",
  "credentials_exists": true,
  "project_id": "roomproject-e178b"
}
```

### Step 2: Check Firebase Service Account
Kailangan ng **firebase-service-account.json** file para sa Firestore operations.

1. Pumunta sa [Firebase Console](https://console.firebase.google.com/)
2. Piliin ang project: **roomproject-e178b**
3. Click **Project Settings** (gear icon)
4. Pumunta sa **Service Accounts** tab
5. Click **Generate new private key**
6. I-download ang JSON file
7. I-save bilang `firebase-service-account.json` sa root ng `backend-app` folder

### Step 3: Verify File Location
Dapat nasa:
```
backend-app/
  ├── firebase-service-account.json  ← Dito dapat
  ├── google-services.json
  ├── composer.json
  └── ...
```

### Step 4: Check Backend Logs
Pagkatapos mag-register, check ang logs:

```bash
# Windows PowerShell
Get-Content backend-app\storage\logs\laravel.log -Tail 100 | Select-String "Firestore"
```

Look for:
- `FirestoreUserRepository: User document created successfully` ✅
- `FirebaseAuthController: Failed to create user in Firestore` ❌

### Step 5: Check Firestore Rules
Sa Firebase Console > Firestore Database > Rules, dapat may permission:

```javascript
rules_version = '2';
service cloud.firestore {
  match /databases/{database}/documents {
    match /users/{userId} {
      allow read, write: if request.auth != null && request.auth.uid == userId;
      // O para sa testing, pwede temporary:
      // allow read, write: if true;
    }
  }
}
```

**Note:** Para sa backend operations gamit ang Service Account, hindi kailangan ng rules dahil admin access ang Service Account.

## Manual Test: Create User sa Firestore

Pwede mong i-test manually kung ang Firestore ay working:

```bash
# Test registration
curl -X POST http://192.168.1.16:8000/api/firebase/register \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Test User",
    "email": "test@example.com",
    "password": "password123"
  }'
```

Pagkatapos, check ang logs kung successful ang Firestore creation.

## Common Issues

### Issue 1: "Firestore database is not initialized"
**Solution:** 
- Check kung may `firebase-service-account.json` file
- Verify ang path sa `config/firebase.php`
- Check kung valid ang JSON file

### Issue 2: "Permission denied" o "Unauthenticated"
**Solution:**
- Verify ang Service Account ay may proper permissions
- Check Firestore rules (dapat allow ang writes)
- Verify ang project_id ay correct

### Issue 3: Collection ay hindi lumalabas
**Solution:**
- Ang collection ay **automatic na lalabas** kapag may first document
- Kung walang collection, ibig sabihin hindi successful ang document creation
- Check ang logs para sa errors

## Verification

Pagkatapos ng successful registration:

1. **Check Laravel Logs:**
   ```
   FirebaseAuthController: User created successfully in Firestore
   FirestoreUserRepository: User document created successfully
   ```

2. **Check Firebase Console:**
   - Pumunta sa Firebase Console > Firestore Database
   - Dapat may "users" collection na
   - Click ang collection para makita ang documents

3. **Check Document Structure:**
   ```
   users/
     {firebase_uid}/
       firebase_uid: "..."
       name: "..."
       email: "..."
       created_at: "..."
       updated_at: "..."
   ```

## Important Notes

- **Collection ay automatic created** - Hindi kailangan manually i-create
- **Service Account required** - Kailangan ng `firebase-service-account.json` para sa backend Firestore operations
- **google-services.json vs firebase-service-account.json:**
  - `google-services.json` = Para sa client apps (React Native, Android, iOS)
  - `firebase-service-account.json` = Para sa backend/server-side operations
- **Both are needed** pero iba ang purpose

## Still Not Working?

1. Test ang Firestore connection: `GET /api/firebase/test-firestore`
2. Check backend logs para sa specific errors
3. Verify ang Service Account file ay valid JSON
4. Check kung ang Firebase project ay active at hindi suspended
5. Verify ang internet connection (kailangan ng connection sa Google Cloud)

