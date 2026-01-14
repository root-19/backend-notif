# How to Check Firestore Configuration from Logs

## Quick Check

Pagkatapos mag-start ng backend, check ang logs:

```bash
# Windows PowerShell
Get-Content backend-app\storage\logs\laravel.log -Tail 100 | Select-String "Firebase\|Firestore\|AppServiceProvider"
```

## What to Look For

### ✅ SUCCESS - Firestore is Configured

Look for these log entries:

```
FirebaseService: Initialization complete
  status: FULLY_CONFIGURED
  firestore_available: true

AppServiceProvider: ✅✅✅ SUCCESS ✅✅✅
  status: COLLECTION_CREATED
  collection: users
```

### ❌ ERROR - Firestore Not Configured

Look for these error patterns:

#### Error 1: Credentials File Not Found
```
AppServiceProvider: ❌ CREDENTIALS FILE NOT FOUND
  path: /path/to/firebase-service-account.json
  credentials_exists: false
```

**Solution:** Download service account file from Firebase Console

#### Error 2: Invalid JSON
```
AppServiceProvider: ❌ INVALID JSON IN CREDENTIALS FILE
  json_error: ...
```

**Solution:** Re-download service account file

#### Error 3: Database Not Initialized
```
AppServiceProvider: ❌ FIRESTORE DATABASE NOT INITIALIZED
```

**Solution:** Check FirebaseService logs for initialization errors

#### Error 4: Missing Required Fields
```
FirebaseService: Missing required fields in credentials file
  missing_fields: [type, project_id, private_key, client_email]
```

**Solution:** Re-download service account file

## Complete Log Flow (Success Case)

When everything is configured correctly, you should see:

```
1. FirebaseService: Starting initialization
2. FirebaseService: Loaded configuration from google-services.json
3. FirebaseService: Checking Firestore credentials
   credentials_exists: true
4. FirebaseService: Credentials file validated
5. FirebaseService: Admin SDK initialized successfully
   firestore_initialized: true
6. FirebaseService: Initialization complete
   status: FULLY_CONFIGURED
   firestore_available: true

7. AppServiceProvider: ============================================
8. AppServiceProvider: FIRESTORE INITIALIZATION CHECK
9. AppServiceProvider: Configuration Check
   credentials_exists: true
10. AppServiceProvider: ✅ Credentials file is valid JSON
11. AppServiceProvider: ✅ Firestore database initialized successfully
12. AppServiceProvider: ✅✅✅ SUCCESS ✅✅✅
    status: COLLECTION_CREATED
```

## Complete Log Flow (Error Case)

When Firestore is NOT configured:

```
1. FirebaseService: Starting initialization
2. FirebaseService: Loaded configuration from google-services.json
3. FirebaseService: Checking Firestore credentials
   credentials_exists: false ❌
4. FirebaseService: Credentials file not found - Firestore will not be available
   firestore_status: DISABLED
5. FirebaseService: Initialization complete
   status: PARTIALLY_CONFIGURED
   firestore_available: false

6. AppServiceProvider: ❌ CREDENTIALS FILE NOT FOUND
   action_required: Download firebase-service-account.json
```

## Search Patterns

### Check if Firestore is Available
```bash
Get-Content backend-app\storage\logs\laravel.log | Select-String "firestore_available.*true"
```

### Check for Errors
```bash
Get-Content backend-app\storage\logs\laravel.log | Select-String "❌\|ERROR\|FAILED"
```

### Check Initialization Status
```bash
Get-Content backend-app\storage\logs\laravel.log | Select-String "status.*FULLY_CONFIGURED\|status.*PARTIALLY_CONFIGURED\|status.*COLLECTION_CREATED"
```

### Check Credentials File
```bash
Get-Content backend-app\storage\logs\laravel.log | Select-String "credentials_exists\|CREDENTIALS FILE"
```

## Real-time Monitoring

Para makita ang logs habang nag-start ang backend:

```bash
# Windows PowerShell
Get-Content backend-app\storage\logs\laravel.log -Wait -Tail 50
```

O kung gusto mo lang ang Firebase/Firestore logs:

```bash
Get-Content backend-app\storage\logs\laravel.log -Wait | Select-String "Firebase\|Firestore\|AppServiceProvider"
```

## Common Issues & Log Messages

### Issue: No Service Account File
**Log Message:**
```
AppServiceProvider: ❌ CREDENTIALS FILE NOT FOUND
credentials_exists: false
```

**Fix:** Download from Firebase Console

### Issue: Invalid Service Account File
**Log Message:**
```
AppServiceProvider: ❌ INVALID JSON IN CREDENTIALS FILE
```

**Fix:** Re-download service account file

### Issue: Missing Fields
**Log Message:**
```
FirebaseService: Missing required fields in credentials file
missing_fields: [private_key]
```

**Fix:** Re-download service account file

### Issue: Project ID Mismatch
**Log Message:**
```
FirebaseService: Project ID mismatch
config_project_id: roomproject-e178b
credentials_project_id: other-project
```

**Fix:** Use correct service account file for your project

### Issue: Network/Connection Problem
**Log Message:**
```
AppServiceProvider: ❌ GOOGLE CLOUD SERVICE EXCEPTION
error: Connection timeout
```

**Fix:** Check internet connection, firewall settings

## Verification Checklist

After checking logs, verify:

- [ ] `FirebaseService: Initialization complete` shows `status: FULLY_CONFIGURED`
- [ ] `firestore_available: true` in logs
- [ ] `AppServiceProvider: ✅✅✅ SUCCESS ✅✅✅` appears
- [ ] `status: COLLECTION_CREATED` in logs
- [ ] No `❌` error messages related to Firestore
- [ ] `credentials_exists: true` in logs

## Quick Test After Checking Logs

1. **Check logs** - Verify configuration status
2. **Test endpoint:**
   ```bash
   curl http://192.168.1.16:8000/api/firebase/test-firestore
   ```
3. **Check Firebase Console** - Verify users collection exists

