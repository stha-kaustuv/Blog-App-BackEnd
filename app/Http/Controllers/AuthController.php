<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Google_Client;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string',
                'email' => 'required|email|unique:users,email',
                'password' => 'required|string|min:6',
            ]);

            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => bcrypt($validated['password']),
            ]);

            if (User::count() === 1) {
                $user->assignRole('admin');
            } else {
                $user->assignRole('editor');
            }

            $token = $user->createToken('api-token')->plainTextToken;

            return response()->json([
                'message' => 'User registered successfully',
                'user' => $user,
                'token' => $token,
            ], 201);

        } catch (ValidationException $e) {
            $errors = $e->errors();

            if (isset($errors['email']) && in_array('The email has already been taken.', $errors['email'])) {
                return response()->json([
                    'message' => 'User with this email already exists.'
                ], 422);
            }

            return response()->json([
                'message' => 'Validation error',
                'errors' => $errors
            ], 422);
        }
    }


    public function login(Request $request)
    {
        if ($request->provider === 'google') {
            return $this->googleLogin($request);
        }

        // Existing email/password login
        $credentials = $request->only('email', 'password');

        $user = User::where('email', $credentials['email'])->first();

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        $token = $user->createToken('api-token')->plainTextToken;
        $permissions = $user->getAllPermissions()->pluck('name');

        return response()->json([
            'message' => 'User Logged in successfully',
            'token' => $token,
            'user' => $user,
            'permissions' => $permissions,
        ], 200);
    }

// Google login
    protected function googleLogin(Request $request)
    {
        $idToken = $request->token;

        try {
            $client = new Google_Client(['client_id' => env('GOOGLE_CLIENT_ID')]);
            $payload = $client->verifyIdToken($idToken);

            if (!$payload) {
                return response()->json(['message' => 'Invalid Google token'], 401);
            }

            // Check if user exists
            $existingUser = User::where('email', $payload['email'])->first();
            $isNewUser = !$existingUser;

            // Create or get user
            $user = User::firstOrCreate(
                ['email' => $payload['email']],
                [
                    'name' => $payload['name'] ?? 'Google User',
                    'password' => bcrypt(str()->random(16)),
                    'profile_image' => $payload['picture'] ?? null,
                ]
            );

            // Assign role ONLY if this is a newly created user
            if ($isNewUser) {
                if (User::count() === 1) {
                    $user->assignRole('admin');
                } else {
                    $user->assignRole('editor');
                }
            }

            // Optional: update profile picture if changed
            if ($payload['picture'] && $user->profile_image !== $payload['picture']) {
                $user->update(['profile_image' => $payload['picture']]);
            }

            $token = $user->createToken('api-token')->plainTextToken;
            $permissions = $user->getAllPermissions()->pluck('name');

            return response()->json([
                'message' => 'Google login successful',
                'token' => $token,
                'user' => $user,
                'permissions' => $permissions,
            ], 200);

        } catch (\Exception $e) {
            \Log::error('Google login error: '.$e->getMessage());
            return response()->json(['message' => 'Google login failed', 'error' => $e->getMessage()], 500);
        }
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out']);
    }

    public function user()
    {
        $user = auth()->user();
        return response()->json([
            'id'    => $user->id,
            'name'  => $user->name,
            'email' => $user->email,
            'role'  => $user->getRoleNames()->first(),
        ]);
    }
}

