<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidCredentialsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvitationRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\UserProfilePicRequest;
use App\Http\Resources\RegistrationResource;
use App\Http\Resources\UserResource;
use App\Models\Company;
use App\Models\EmailInvitation;
use App\Models\PasswordReset;
use App\Models\User;
use App\Models\UserRoles;
use App\Services\PasswordService;
use App\Services\RegistrationService;
use App\Services\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rule;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;

class AuthController extends Controller
{
    use Notifiable;

    public function __construct(
        private  RegistrationService $registrationService,
        private  TokenService $tokenService,
        private  PasswordService $passwordService,
    ) {
    }

   

     
    //  * * POST /api/register
     

    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->registrationService->register($request->validated());

       // $token=InvitationController::sendemail($result['user']);
        
        return  Response::success('Registration successful.', [
            'user' => new RegistrationResource($result['user']),
            ]
            , 201);
    }

    // **POST /api/login
     
    public function login(LoginRequest $request): JsonResponse
    {
        $rememberToken = null;
        $token=null;
        $user =User::where('email', $request->validated('email'))->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            throw new InvalidCredentialsException;
        }
        $user->update(['remember_token' => null]);

        if ($request->boolean('is_remember')) {
        
        $rememberToken = $this->tokenService->issueTokenFor();
        $hash = hash('sha256', $rememberToken);
        $user->update([
            'last_activity' => now()->timestamp,
            'remembertoken' => $hash,
        ]);
        }
        else{
        $token = $this->tokenService->issueTokenFor();
        $this->tokenService->encryptToken($user,$token);
        }

         return Response::success(
           'Login successful.',[
           'user' => new  RegistrationResource($user),  'token' => $token, 'remembertoken' => $rememberToken],
            200,
           
        );
    }

    public function me(Request $request): JsonResponse
    {
        return Response::success('Profile retrieved successfully.', [
            'user' => new RegistrationResource($request->user()),
        ]);
    }


    

    /**
     ** POST /api/logout
     
     */

    public function logout(Request $request): JsonResponse
    {
     
        $token = $request->attributes->get('current_token');
        
        if( $token){
        $this->tokenService->revoke($token);
        }else{ $request->user()->update(['remembertoken' => null]);}

        return Response::success('Logged out successfully.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min(8)
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ], [
            'password.min' => 'The password must be at least 8 characters long.',
            'password.confirmed' => 'The password and confirm password field does not match.',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return Response::error('The current password is incorrect.', 422);
        }

        $this->passwordService->change($user, $validated['password']);

        return Response::success('Password changed successfully.');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'regex:/^[\pL\s]+$/u'],
            'email' => [
                'sometimes',
                'required',
                'email:rfc,dns',
                'regex:/^\S+$/u',
                Rule::unique('users', 'email')->ignore($request->user()->getKey()),
            ],
            'avatar' => ['sometimes', 'nullable', 'image', 'max:2048'],
        ], [
            'name.regex' => 'The name field may only contain letters and spaces.',
            'email.regex' => 'The email address cannot contain any white spaces.',
        ]);

        $user = $request->user();
        $oldAvatar = $user->avatar;

        if (array_key_exists('avatar', $validated)) {
            if ($validated['avatar'] === null) {
                $user->avatar = null;
            } else {
                $disk = config('profile.avatar.disk', 'public');
                $directory = config('profile.avatar.directory', 'avatars');
                $path = $validated['avatar']->store($directory, $disk);
                $user->avatar = Storage::disk($disk)->url($path);
            }
        }

        if (array_key_exists('name', $validated)) {
            $user->name = preg_replace('/\s+/', ' ', trim($validated['name']));
        }

        if (array_key_exists('email', $validated)) {
            $user->email = $validated['email'];
        }

        $user->save();

        if (
            $oldAvatar
            && $oldAvatar !== $user->avatar
            && str_starts_with($oldAvatar, (string) Storage::disk(config('profile.avatar.disk', 'public'))->url(''))
        ) {
            $relativePath = ltrim(substr($oldAvatar, strlen(Storage::disk(config('profile.avatar.disk', 'public'))->url(''))), '/');
            Storage::disk(config('profile.avatar.disk', 'public'))->delete($relativePath);
        }

        return Response::success('Profile updated successfully.', [
            'user' => new RegistrationResource($user->fresh()),
        ]);
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            return Response::error('The password is incorrect.', 422);
        }

        $token = $request->attributes->get('current_token');
        if ($token) {
            $this->tokenService->revoke($token);
        }

        if ($user->avatar) {
            $disk = config('profile.avatar.disk', 'public');
            $diskUrl = rtrim((string) Storage::disk($disk)->url(''), '/');
            if (str_starts_with($user->avatar, $diskUrl)) {
                $relativePath = ltrim(substr($user->avatar, strlen($diskUrl)), '/');
                Storage::disk($disk)->delete($relativePath);
            }
        }

        $user->delete();

        return Response::success('Account deleted successfully.');
    }

    


   

 //  * * POST /forgetpassword/{token}

 public function forgetpassword(Request $request,string $token): JsonResponse
    {
        $validatedData = $request->validate([
                 'password' => ['required', 'string', 
                        Password::min(8)
                            ->mixedCase()      // Requires at least one uppercase and one lowercase letter
                            ->numbers()        // Requires at least one number
                            ->symbols()        // Requires at least one special character
                        ,'confirmed'],
                ],[ 'password.min' => 'The password must be at least 8 characters long.',
                    'password.confirmed'=>'he password and confirm password field does not match.',
                ]);

        $passtoken= PasswordReset::where('token', $token)->first();

        $user = User::findOrFail($passtoken->user_id); 
        
        $user->update([ 
            'password' => Hash::make($validatedData['password'])
        ]);

        $passtoken->delete();


         return Response::success(
           'Password Reset successful.',[
           'user' => new  RegistrationResource($user)],
            200,
        );
    }


     public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'old_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'different:old_password', 
            Password::min(8)
             ->mixedCase()      // Requires at least one uppercase and one lowercase letter
            ->numbers()        // Requires at least one number
            ->symbols() ,'confirmed']       // Requires at least one special character],
        ]);

        $user = $request->user();

        if (! $user || ! Hash::check($validated['old_password'], $user->password)) {
            

            return Response::error(
           'Old password is incorrect.',
            422,
        );
        }

        $user->update([
            'password' => Hash::make($validated['new_password']),
        ]);
         return Response::success(
           'Password changed successful.',[
           'user' => new  RegistrationResource($user)],
            200,
        );
       
    }


   

}
