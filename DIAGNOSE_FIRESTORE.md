# Diagnose: Bakit Walang Users Collection

## Quick Diagnostic Steps

### Step 1: Test Firestore Connection
```bash
curl http://192.168.1.16:8000/api/firebase/test-firestore
```

O buksan sa browser: `http://192.168.1.16:8000/api/firebase/test-firestore`

**Check ang response:**
- `firestore_initialized: true` ✅ = Firestore ay initialized
- `firestore_initialized: false` ❌ = Walang service account file o invalid

### Step 2: Check Service Account File
```bash
# Check kung may file
dir backend-app\firebase-service-account.json

# O sa PowerShell
Test-Path backend-app\firebase-service-account.json
```

**Kung wala:**
1. Pumunta sa [Firebase Console](https://console.firebase.google.com/)
2. Project: **roomproject-e178b**
3. Project Settings > Service Accounts
4. Generate new private key
5. I-save bilang `firebase-service-account.json` sa `backend-app` folder

### Step 3: Check Backend Logs
```bash
# Check initialization logs
Get-Content backend-app\storage\logs\laravel.log -Tail 50 | Select-String "AppServiceProvider"
```

**Look for:**
- `Firestore users collection initialized successfully` ✅
- `Firestore database not initialized` ❌
- `Failed to initialize Firestore users collection` ❌

### Step 4: Manual Initialize Collection
Kung hindi automatic, pwede mong manually i-initialize:

```bash
curl -X POST http://192.168.1.16:8000/api/firebase/init-users-collection
```

O buksan sa browser: `http://192.168.1.16:8000/api/firebase/init-users-collection`

## Common Issues & Solutions

### Issue 1: "Firestore database not initialized"
**Cause:** Walang `firebase-service-account.json` file

**Solution:**
1. Download Service Account key from Firebase Console
2. I-save bilang `firebase-service-account.json` sa `backend-app` folder
3. I-restart ang backend server

### Issue 2: "Invalid credentials"
**Cause:** Invalid o corrupted ang service account file

**Solution:**
1. Generate new Service Account key
2. Replace ang old file
3. I-restart ang backend server

### Issue 3: Collection ay hindi lumalabas sa Firebase Console
**Cause:** 
- Collection ay hindi pa na-create (walang documents)
- O may error sa initialization

**Solution:**
1. Check logs para sa errors
2. Try manual initialization: `POST /api/firebase/init-users-collection`
3. O mag-register ng user para ma-create ang collection

### Issue 4: "Permission denied"
**Cause:** Service Account ay walang proper permissions

**Solution:**
1. Verify ang Service Account ay may "Firebase Admin SDK Administrator Service Agent" role
2. O sa Firebase Console, check ang IAM permissions

## Verification Checklist

- [ ] `firebase-service-account.json` file exists sa `backend-app` folder
- [ ] File ay valid JSON (pwede mong i-open at check)
- [ ] Backend logs show "Firestore users collection initialized successfully"
- [ ] Test endpoint shows `firestore_initialized: true`
- [ ] Manual initialization endpoint returns success
- [ ] Firebase Console shows "users" collection

## Step-by-Step Fix

1. **Check kung may service account file:**
   ```bash
   Test-Path backend-app\firebase-service-account.json
   ```

2. **Kung wala, download:**
   - Firebase Console > Project Settings > Service Accounts
   - Generate new private key
   - I-save sa `backend-app` folder

3. **I-restart ang backend:**
   ```bash
   # Stop ang current server (Ctrl+C)
   # Then start ulit
   php artisan serve --host=0.0.0.0 --port=8000
   ```

4. **Check logs:**
   ```bash
   Get-Content backend-app\storage\logs\laravel.log -Tail 20
   ```

5. **Test Firestore:**
   ```bash
   curl http://192.168.1.16:8000/api/firebase/test-firestore
   ```

6. **Manual initialize kung kailangan:**
   ```bash
   curl -X POST http://192.168.1.16:8000/api/firebase/init-users-collection
   ```

7. **Check Firebase Console:**
   - Dapat may "users" collection na
   - May `_initialized` document

## Still Not Working?

1. **Check exact error sa logs:**
   ```bash
   Get-Content backend-app\storage\logs\laravel.log -Tail 100 | Select-String "error" -Context 5
   ```

2. **Verify Service Account file content:**
   - Open `firebase-service-account.json`
   - Dapat may `type: "service_account"`
   - Dapat may `project_id: "roomproject-e178b"`
   - Dapat may `private_key` at `client_email`

3. **Test internet connection:**
   - Firestore ay kailangan ng internet connection
   - Check kung may firewall blocking Google Cloud

4. **Check Firebase project status:**
   - Verify ang project ay active
   - Check kung may billing issues (kung required)

