<?php

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\UnifiedAuthController;
use App\Http\Controllers\AuthLoginController;
use App\Http\Controllers\RegistrationController;
use App\Http\Middleware\CorsMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

// Apply CORS middleware to all auth routes
Route::middleware([CorsMiddleware::class])->group(function () {
    // Login endpoint
    Route::post('/login', AuthLoginController::class);
    Route::post('/forgot-password', [\App\Http\Controllers\Auth\AccountRecoveryController::class, 'sendResetLink'])->middleware('throttle:5,1');
    Route::post('/reset-password', [\App\Http\Controllers\Auth\AccountRecoveryController::class, 'reset'])->middleware('throttle:5,1');
    Route::post('/contact', \App\Http\Controllers\ContactController::class)->middleware('throttle:3,1');

    // Registration endpoints
    Route::prefix('registration')->group(function () {
        Route::get('/sports', [RegistrationController::class, 'getSports']);
        Route::post('/facilities/search', [RegistrationController::class, 'searchFacilities']);
        Route::post('/register', [RegistrationController::class, 'register']);

        // Email verification endpoints
        Route::get('/verify-email', [EmailVerificationController::class, 'verify'])->name('verification.verify');
        Route::post('/resend-verification', [EmailVerificationController::class, 'resend'])->middleware('throttle:3,1')->name('verification.resend');
    });

    // Unified authentication endpoint
    Route::post('/auth', [UnifiedAuthController::class, 'authenticate']);

    // Google OAuth callback for mobile apps
    Route::post('/auth/google/callback', [GoogleAuthController::class, 'callback']);

    /*
     * Test/debug endpoints: ONLY registered when APP_ENV=local (security)
     */
    (function () {
        if (config('app.env') !== 'local') {
            return;
        }
        Route::post('/auth/test-google', function () {
            $adapter = new \App\Services\Auth\Providers\GoogleAuthAdapter;
            $result = $adapter->verifyToken('demo_google_access_token_123');

            return response()->json([
                'token' => 'demo_google_access_token_123',
                'verify_result' => $result,
                'timestamp' => now()->toISOString(),
            ]);
        });
        Route::post('/auth/mobile-test', function () {
            try {
                // Create or get a test user
                $user = User::where('email', 'mobile@test.com')->first();

                if (! $user) {
                    $user = User::create([
                        'first_name' => 'Mobile',
                        'last_name' => 'Test',
                        'email' => 'mobile@test.com',
                        'password' => Hash::make('password123'),
                        'email_verified_at' => now(),
                        'is_active' => true,
                        'auth_provider' => 'google',
                        'auth_provider_id' => 'mobile_test_user',
                    ]);
                }

                // Generate token
                $tokenResult = $user->createToken('auth-token');
                $token = $tokenResult->accessToken;

                return response()->json([
                    'success' => true,
                    'message' => 'Mobile authentication successful',
                    'data' => [
                        'user' => [
                            'id' => $user->id,
                            'first_name' => $user->first_name,
                            'last_name' => $user->last_name,
                            'email' => $user->email,
                            'auth_provider' => $user->auth_provider,
                            'auth_provider_id' => $user->auth_provider_id,
                            'profile_picture' => $user->profile_picture,
                            'email_verified_at' => $user->email_verified_at,
                            'is_active' => $user->is_active,
                            'date_of_birth' => $user->date_of_birth,
                            'gender' => $user->gender,
                            'location' => $user->location,
                            'radius' => $user->radius,
                            'main_goal' => $user->main_goal,
                        ],
                        'token' => [
                            'accessTokenId' => $token,
                            'tokenType' => 'Bearer',
                            'expiresIn' => 60 * 24 * 30, // 30 days
                            'accessToken' => $token,
                        ],
                    ],
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mobile authentication failed: '.$e->getMessage(),
                ], 500);
            }
        });
        Route::post('/auth/debug', function () {
            return response()->json([
                'message' => 'Debug endpoint working',
                'timestamp' => now()->toISOString(),
            ]);
        });
    })();
});

// Protected auth routes. Existing sessions stay usable when email_verified_at is
// null so people who already signed in are not locked out. Login still refuses
// an unverified email, and new email registration does not issue a token.
Route::middleware('auth:api')->group(function () {
    Route::post('/logout', [\App\Http\Controllers\Auth\AuthController::class, 'logout']);
    Route::post('/logout/others', [\App\Http\Controllers\Auth\AuthController::class, 'logoutOthers']);
    Route::post('/logout/all', [\App\Http\Controllers\Auth\AuthController::class, 'logoutAll']);
    Route::get('/me', [\App\Http\Controllers\Auth\AuthController::class, 'me']);
    Route::get('/user', [\App\Http\Controllers\Auth\AuthController::class, 'me']);
});
