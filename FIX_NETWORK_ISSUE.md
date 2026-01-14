# Fix Network Request Failed Issue

## Problem
"Network request failed" error kapag nagre-register o naglo-login. Hindi nakakarating sa backend at hindi napupunta sa Firestore.

## Solutions Applied

### 1. Updated API URL for Physical Device
Updated `notify-app/services/api.ts`:
- Changed from `http://10.0.2.2:8000/api` (emulator only)
- To `http://192.168.1.16:8000/api` (physical device)

### 2. Added CORS Support
Added CORS headers sa backend para payagan ang requests from mobile app.

### 3. Verify Backend is Running
Make sure ang backend server ay running:
```bash
cd backend-app
php artisan serve --host=0.0.0.0 --port=8000
```

## Testing Steps

1. **Check if backend is accessible:**
   - Open browser: `http://192.168.1.16:8000/api/firebase/register`
   - Dapat may response (even if error, dapat may response)

2. **Check firewall:**
   - Make sure Windows Firewall allows port 8000
   - Or temporarily disable firewall for testing

3. **Test API directly:**
   ```bash
   curl -X POST http://192.168.1.16:8000/api/firebase/register \
     -H "Content-Type: application/json" \
     -d '{"name":"Test","email":"test@test.com","password":"password123","password_confirmation":"password123"}'
   ```

4. **Check logs:**
   - Check backend logs: `storage/logs/laravel.log`
   - Check frontend console logs

## Important Notes

- **Physical Device**: Use `http://192.168.1.16:8000/api` (your computer's IP)
- **Emulator**: Use `http://10.0.2.2:8000/api` (Android) or `http://localhost:8000/api` (iOS)
- **Same Network**: Make sure phone and computer are on the same WiFi network

## If Still Not Working

1. Check if backend server is accessible from phone browser
2. Check Windows Firewall settings
3. Try using `http://localhost:8000/api` if testing on web/simulator
4. Check if port 8000 is not blocked by antivirus

