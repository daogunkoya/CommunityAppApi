<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    /**
     * Handle user login (legacy endpoint for backward compatibility)
     */
    public function login(Request $request)
    {
        // Redirect to new unified auth endpoint
        $request->merge([
            'auth_type' => 1, // EMAIL
            'credentials' => [
                'email' => $request->input('email'),
                'password' => $request->input('password'),
            ],
        ]);

        // Call the unified auth controller
        $unifiedController = app(\App\Http\Controllers\Auth\UnifiedAuthController::class);

        return $unifiedController->authenticate($request);
    }

    /**
     * Handle user logout
     */
    public function logout(Request $request)
    {
        $request->user()->revokeCurrentAccessToken();

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully',
        ]);
    }

    public function logoutAll(Request $request)
    {
        $request->user()->revokeAllAccessTokens();

        return response()->json([
            'success' => true,
            'message' => 'Signed out of all devices',
        ]);
    }

    public function logoutOthers(Request $request)
    {
        $request->user()->revokeOtherAccessTokens();

        return response()->json([
            'success' => true,
            'message' => 'Signed out of other devices',
        ]);
    }

    /**
     * Get current authenticated user
     */
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => [
                'user' => new UserResource($user),
            ],
        ]);
    }
}
