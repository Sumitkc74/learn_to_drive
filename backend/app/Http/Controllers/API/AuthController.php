<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\BaseController as BaseController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\AppSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AuthController extends BaseController
{
    public function register(Request $request){
        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }
        //validate — same terms/age gate as web and Google registration.
        $rules = [
            'name' => 'required|string',
            'email' => 'required|string|email|max:255|unique:users,email',
            'phoneNumber' => 'required|digits:10',
            'password' => ['required', 'confirmed', Password::min(8)],
            'terms' => ['accepted'],
            'age' => ['accepted'],
        ];

        $validator = Validator::make($request->all(), $rules);

        if($validator->fails()){
            return response()->json($validator->errors(), 400);
        }
        if (User::emailTakenByAnother($request->email)) {
            return response()->json(['email' => [__('validation.unique', ['attribute' => 'email'])]], 400);
        }

        //create new user in table
        try {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'phoneNumber' => $request->phoneNumber,
                'password' =>Hash::make($request->password),
                'role' => 'User',
                'profileImage' => 'dist/img/avatar.png',
                'is_active' => true,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Uniqueness race: another request claimed the email first.
            return response()->json(['email' => [__('validation.unique', ['attribute' => 'email'])]], 400);
        }


        // $user->addMedia('/public/dist/image.jpg')->toMediaCollection('avatar');

        $expiresAt = Carbon::now()->addDays(AppSetting::read('access_token_expiry_days'));
        $token = $user->createToken('Personal Access Token', ['*', 'mfa-verified'], $expiresAt);
        $text= $token->plainTextToken;

        $user = $user->only([
            'id',
            'name',
            'email',
            'phoneNumber',
            'role',
            'profileImage',
        ]);
        $token = [
            'access_token' => $text,
            'token_type' => 'Bearer',
            'expires_at' => Carbon::parse(
                $expiresAt
            )->toIso8601String()
        ];
        return response()->json([
            'status' => true,
            'message' => 'User Registered Successfully.',
            'data' => ['user' => $user, 'token' => $token,]
        ]);
    }

    public function login(Request $request) {
        //validate
        $rules = [
            'email' => 'required|email',
            'password' => 'required|string'
        ];
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            $response['message'] = $validator->messages()->first();
            $response['status'] = false;
            return $response;
        }

        $email = User::normalizeEmail($request->email);
        if ($locked = \App\Support\LoginLockout::lockedFor($email)) {
            return response()->json(['message' => __('Too many sign-in attempts. Please try again in :minutes minute(s).', ['minutes' => (int) ceil($locked / 60)])], 429);
        }

        $user = User::findByEmailInsensitive($email);

        if (!$user || !Hash::check($request->password, $user->password)) {
            \App\Support\LoginLockout::recordFailure($email);
            return response()->json(['message' => 'The provided credentials are incorrect.'], 401);
        }
        if (!$user->is_active) {
            return response()->json(['message' => 'This account is suspended. Contact an administrator.'], 403);
        }

        $user->update(['last_login_at' => now()]);

        if ($user->mfa_secret) {
            $request->validate(['mfa_code'=>'nullable|string|max:64']);
            if(!$request->filled('mfa_code') || !app(\App\Services\AccountMfa::class)->consume($user,$request->mfa_code)) {
                if ($request->filled('mfa_code')) \App\Support\LoginLockout::recordFailure($email);
                return response()->json(['message'=>'Enter a fresh authenticator code or unused recovery code.', 'mfa_required'=>true],403);
            }
        }

        \App\Support\LoginLockout::clear($email);
        $expiresAt = Carbon::now()->addDays(AppSetting::read('access_token_expiry_days'));
        $token = $user->createToken('Personal Access Token', ['*', 'mfa-verified'], $expiresAt);
        $text= $token->plainTextToken;

        // $response = ['user' => $user, 'token' => $token, 'message' => 'User Login Successful'];
        // return response()->json($response, 200);

        // $user = $request->user();

        // $tokenResult = $user->createToken('Personal Access Token');
        // $token = $tokenResult->token->plainTextToken;
        // if ($request->remember_me)
        // $token->save();
        $user = $user->only([
            'id',
            'name',
            'email',
            'phoneNumber',
            'role',
            'profileImage',
        ]);
        $token = [
            'access_token' => $text,
            'token_type' => 'Bearer',
            'expires_at' => Carbon::parse(
                $expiresAt
            )->toIso8601String()
        ];

        return response()->json([
            'status' => true,
            'user' => $user,
            'token' => $token,
            'message' => 'User Login Successful',
        ], 200);
    }

    public function changePassword(Request $request) {
        //validate
        $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'status' => false,
                'message' => 'The current password is incorrect.',
            ], 422);
        }

        $user->password = Hash::make($request->new_password);
        $user->must_change_password = false;
        $user->setRememberToken(\Illuminate\Support\Str::random(60));

        if ($user->save()) {
            // Keep the current authenticated session; revoke all other API tokens.
            $user->tokens()->where('id', '!=', $user->currentAccessToken()?->getKey())->delete();
            return response()->json([
                'status' => true,
                'message' => 'Password updated successfully',
            ], 200);
        } else {
            return response()->json(['status' => false, 'message' => 'Error occured! Please try again'], 500);
        }
    }

    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $rules = [
            'email' => 'required',
            'name' => 'required|string',
            'phoneNumber' => 'required|numeric',
            'profileImage' => 'required',
        ];
        $validator = Validator::make($request->all(), $rules);

        if($validator->fails()){
            return response()->json($validator->errors(), 400);
        }
        try {
            $user->Update($request->only('name', 'email', 'phoneNumber'));

            if ($request->hasFile('profileImage') && $request->profileImage != '') {
                $user->clearMediaCollection();
                $user->addMedia($request->profileImage)->toMediaCollection();
            }
        } catch (\Exception $e) {
            return response()->json(['message' => 'Could not update the profile'], 500);
        }

        return response()->json(['user' => $user, 'message' => 'Profile updated successfully'], 200);
    }

    // public function resetPassword(Request $req)
    // {
    //     $rules = [
    //         'email' => 'required|string',
    //     ];
    //     $req->validate($rules);

        //find email from users table
        //     $user = User::where('email', $req->email)->where('verification_code',
        //     $req ->verification_code)->first();

        //     if(!$user) {
        //         return response()->json(['message' => 'Invalid code'], 400);
        //     }

        //     $user->password = Hash::make($req->new_password);
        //     $user->verification_code = NULL;

        //     if($user->save()) {
        //         return response()->json(['message' => 'Password updated successfully'], 200);
        //     }
        //     else{
        //         return response()->json(['message' => 'Error occured! Please try again'], 500);
        //     }

        //     return response()->json(['message' => 'No user found'], 400);

        // $user = User::where('email', $req->email)->first();

        // if($user){
        //     $token = Str::random(40);

        // }

        // PasswordReset::updateOrCreate(
        //     ['email' => $req -> email],
        //     [
        //         'email' => $req -> email,
        //         'token' => $token,
        //     ],
        // );
    // }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'status' => true,
            'message' => 'Successfully logged out'
        ], 200);
    }
}
