# Fix: CONFIGURATION_NOT_FOUND Error

## Problem
Firebase REST API is returning `CONFIGURATION_NOT_FOUND` error when trying to create users.

## Error in Logs
```
Firebase REST API: User creation failed
error_message: "CONFIGURATION_NOT_FOUND"
status: 400
```

## Root Cause
This error means:
1. **Firebase Authentication is not enabled** in Firebase Console
2. **Identity Toolkit API is not enabled** in Google Cloud Console
3. **API key is invalid** or belongs to different project

## Solution Steps

### Step 1: Enable Firebase Authentication

1. Go to [Firebase Console](https://console.firebase.google.com/)
2. Select your project: **roomproject-e178b**
3. Click **Authentication** in left sidebar
4. Click **Get Started** (if not enabled yet)
5. Go to **Sign-in method** tab
6. Enable **Email/Password** provider
7. Click **Save**

### Step 2: Enable Identity Toolkit API

1. Go to [Google Cloud Console](https://console.cloud.google.com/)
2. Select project: **roomproject-e178b**
3. Go to **APIs & Services** > **Library**
4. Search for **Identity Toolkit API**
5. Click **Enable**

### Step 3: Verify API Key

1. Go to Firebase Console > Project Settings
2. Check **Project ID**: Should be `roomproject-e178b`
3. Check **Web API Key**: Should match your `google-services.json`
4. Verify the API key in `google-services.json` matches:
   ```
   "current_key": "AIzaSyCHJZhzF-ThAdu4ujFiYWwSWveawWAXK48"
   ```

### Step 4: Verify Project Configuration

Check `backend-app/config/firebase.php`:
```php
'project_id' => 'roomproject-e178b',
'api_key' => 'AIzaSyCHJZhzF-ThAdu4ujFiYWwSWveawWAXK48',
```

## Verification

After enabling Authentication and API:

1. **Test in Firebase Console:**
   - Go to Authentication > Users
   - Try to manually add a test user
   - If this works, Firebase Auth is configured correctly

2. **Test API endpoint:**
   ```bash
   curl -X POST http://192.168.1.16:8000/api/firebase/register \
     -H "Content-Type: application/json" \
     -d '{"name":"Test User","email":"test@example.com","password":"password123"}'
   ```

3. **Check logs:**
   - Should see `Firebase REST API: User created successfully`
   - Should NOT see `CONFIGURATION_NOT_FOUND`

## Common Issues

### Issue 1: Authentication Not Enabled
**Symptom:** `CONFIGURATION_NOT_FOUND` error
**Solution:** Enable Email/Password in Firebase Console > Authentication

### Issue 2: Identity Toolkit API Not Enabled
**Symptom:** `CONFIGURATION_NOT_FOUND` error
**Solution:** Enable Identity Toolkit API in Google Cloud Console

### Issue 3: Wrong API Key
**Symptom:** `CONFIGURATION_NOT_FOUND` or `INVALID_API_KEY`
**Solution:** Verify API key matches project and has correct permissions

## Quick Checklist

- [ ] Firebase Authentication enabled
- [ ] Email/Password sign-in method enabled
- [ ] Identity Toolkit API enabled in Google Cloud
- [ ] API key matches project_id
- [ ] API key has correct permissions

## Still Not Working?

1. **Double-check Firebase Console:**
   - Authentication > Sign-in method > Email/Password = Enabled
   
2. **Check Google Cloud Console:**
   - APIs & Services > Enabled APIs > Identity Toolkit API = Enabled
   
3. **Verify API Key:**
   - Firebase Console > Project Settings > Web API Key
   - Should match `google-services.json`

4. **Check Project ID:**
   - Firebase Console > Project Settings > Project ID
   - Should be `roomproject-e178b`

