# Firestore Setup Guide - Fix "No Users in Firestore" Issue

## Problem
Users are being registered pero walang lumalabas sa Firestore database.

## Root Cause
Firestore ay hindi properly initialized dahil kailangan ng **Firebase Service Account JSON file**.

## Solution

### Step 1: Get Firebase Service Account Key

1. Pumunta sa [Firebase Console](https://console.firebase.google.com/)
2. Piliin ang project: **linkod-28d14**
3. Click **Project Settings** (gear icon)
4. Pumunta sa **Service Accounts** tab
5. Click **Generate new private key**
6. I-download ang JSON file

### Step 2: Save Service Account File

1. I-save ang downloaded file bilang `firebase-service-account.json`
2. Ilagay sa root ng `backend-app` folder:
   ```
   backend-app/
     ├── firebase-service-account.json  ← Dito
     ├── google-services.json
     ├── composer.json
     └── ...
   ```

### Step 3: Update Configuration

Update `backend-app/config/firebase.php` o `.env`:

```php
// config/firebase.php
'credentials' => env('FIREBASE_CREDENTIALS', base_path('firebase-service-account.json')),
```

O sa `.env`:
```env
FIREBASE_CREDENTIALS=firebase-service-account.json
```

### Step 4: Verify Setup

1. Check kung naka-install ang Firebase SDK:
   ```bash
   cd backend-app
   composer show kreait/firebase-php
   ```

2. Check backend logs:
   ```bash
   tail -f storage/logs/laravel.log
   ```

3. Try mag-register ulit at check ang logs kung may error

## Important Notes

- **google-services.json** = Para sa Android/iOS client apps
- **firebase-service-account.json** = Para sa backend/server-side Firestore operations
- Parehong kailangan pero iba ang purpose

## Testing

After setup, try mag-register:
1. Check backend logs: `storage/logs/laravel.log`
2. Check Firebase Console > Firestore Database
3. Dapat may "users" collection na may documents

## Common Errors

### Error: "Firestore database is not initialized"
- **Solution**: Check kung naka-save ang `firebase-service-account.json` sa tamang location
- **Solution**: Check kung tama ang path sa config

### Error: "Permission denied"
- **Solution**: Check Firebase Service Account permissions sa Firebase Console
- **Solution**: Make sure ang service account ay may Firestore permissions

### Error: "Invalid credentials"
- **Solution**: Re-download ang service account JSON file
- **Solution**: Check kung tama ang file format (dapat JSON)

