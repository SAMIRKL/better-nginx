<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\User\APIUserShowResource;
use App\Http\Requests\API\REST\V1\Dashboard\Auth\APIDashboardAuthLoginRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Auth\APIDashboardAuthProfileUpdateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Auth\APIDashboardAuthPasswordUpdateRequest;

class AuthController
{
    // after this many bad passwords in a row the account is locked for LOCK_MINUTES
    const MAX_ATTEMPTS = 10;
    const LOCK_MINUTES = 15;

    public function login(APIDashboardAuthLoginRequest $request): Response
    {
        $user = User::where('username', $request->input('username'))->first();

        if ($user && $user->isLocked()) {
            Audit::record('auth.login', $user, ['reason' => 'locked'], 'failure', $user->id);
            return APIResponse::locked(
                ['locked_until' => $user->locked_until],
                'Too many failed attempts. The account is locked until ' . $user->locked_until->toDateTimeString()
            );
        }

        if (! $user || ! Hash::check($request->input('password'), $user->password)) {
            if ($user) {
                $user->failed_attempts = $user->failed_attempts + 1;
                if ($user->failed_attempts >= self::MAX_ATTEMPTS) {
                    $user->locked_until = now()->addMinutes(self::LOCK_MINUTES);
                    $user->failed_attempts = 0;
                }
                $user->save();
            }
            // never log the attempted password, only who tried
            Audit::record('auth.login', $user, ['username' => $request->input('username')], 'failure', $user?->id);
            return APIResponse::unprocessableEntity(
                ['username' => ['The provided credentials are incorrect.']],
                'The provided credentials are incorrect.'
            );
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        $user->failed_attempts = 0;
        $user->locked_until = null;
        $user->last_login_at = now();
        $user->last_login_ip = $request->ip();
        $user->save();

        Audit::record('auth.login', $user, [], 'success', $user->id);

        return APIResponse::success(new APIUserShowResource($user));
    }

    public function me(Request $request): Response
    {
        return APIResponse::ok(new APIUserShowResource($request->user()));
    }

    public function logout(Request $request): Response
    {
        Audit::record('auth.logout', $request->user());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return APIResponse::ok('Logged out');
    }

    public function updateProfile(APIDashboardAuthProfileUpdateRequest $request): Response
    {
        $user = $request->user();

        foreach (['name', 'email', 'locale'] as $attribute):
            if ($request->has($attribute)):
                $user->setAttribute($attribute, $request->input($attribute));
            endif;
        endforeach;

        $user->save();

        Audit::record('auth.profile_updated', $user, ['fields' => array_keys($request->validated())]);

        return APIResponse::ok(new APIUserShowResource($user));
    }

    public function updatePassword(APIDashboardAuthPasswordUpdateRequest $request): Response
    {
        $user = $request->user();

        if (! Hash::check($request->input('current_password'), $user->password)) {
            Audit::record('auth.password_changed', $user, ['reason' => 'wrong current password'], 'failure');
            return APIResponse::unprocessableEntity(
                ['current_password' => ['Current password is not correct.']],
                'Current password is not correct.'
            );
        }

        $user->password = $request->input('password');
        $user->password_changed_at = now();
        $user->save();

        // kick every other session of this user, keep the current one
        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();
        $request->session()->regenerate();

        Audit::record('auth.password_changed', $user);

        return APIResponse::ok('Password updated');
    }
}
