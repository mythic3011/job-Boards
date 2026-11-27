<?php

namespace App\Http\Controllers;

use App\Services\ProfileService;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileService $profileService,
        private readonly TwoFactorService $twoFactorService
    ) {}

    /**
     * Show the user profile page.
     */
    public function show(): View
    {
        $user = Auth::user();
        $profileData = $this->profileService->getProfileData($user);

        return view('profile.show', $profileData);
    }

    /**
     * Show the profile edit form.
     */
    public function edit(): View
    {
        $user = Auth::user();
        $profileData = $this->profileService->getProfileData($user);

        return view('profile.edit', $profileData);
    }

    /**
     * Update the user's profile information.
     */
    public function update(Request $request): RedirectResponse
    {
        try {
            $user = Auth::user();
            $payload = [
                'nickname' => $request->input('nickname'),
                'email' => $request->input('email'),
            ];

            if ($request->filled('current_password')) {
                $payload['current_password'] = $request->input('current_password');
            }

            if ($request->hasFile('profile_image')) {
                $payload['profile_image'] = $request->file('profile_image');
            }

            // Log the incoming data for debugging
            \Log::info('Profile update attempt', [
                'user_id' => $user->id,
                'submitted_fields' => array_keys($payload),
            ]);

            $this->profileService->updateProfile($user, $payload, $request);

            return redirect()->route('profile.show')
                ->with('success', 'Profile updated successfully.');

        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::warning('Profile update validation failed', [
                'user_id' => Auth::id(),
                'errors' => $e->errors(),
            ]);

            // NOT: keep profile img if fail
            return back()
                ->withErrors($e->errors())
                ->withInput($request->except(['profile_image', 'current_password']));
        } catch (\Exception $e) {
            \Log::error('Profile update failed', [
                'user_id' => Auth::id(),
                'error_class' => $e::class,
                'submitted_fields' => array_keys($payload),
            ]);

            return back()
                ->withErrors(['error' => 'Profile update failed. Please try again.'])
                ->withInput($request->except(['profile_image', 'current_password']));
        }
    }

    /**
     * Show the password change form.
     */
    public function showPasswordForm(): View
    {
        $user = Auth::user();
        $profileData = $this->profileService->getProfileData($user);

        return view('profile.password', $profileData);
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        try {
            $user = Auth::user();
            $payload = [
                'current_password' => $request->input('current_password'),
                'password' => $request->input('password'),
                'password_confirmation' => $request->input('password_confirmation'),
            ];

            if ($request->has('two_factor_code')) {
                $payload['two_factor_code'] = $request->input('two_factor_code');
            }

            $this->profileService->updatePassword($user, $payload, $request);

            return redirect()->route('profile.show')
                ->with('success', 'Password updated successfully.');

        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()
                ->withErrors($e->errors(), 'updatePassword');
        } catch (\Exception $e) {
            \Log::error('Password update failed', [
                'user_id' => Auth::id(),
                'error_class' => $e::class,
                'submitted_fields' => array_keys($payload),
            ]);

            return back()
                ->withErrors(['error' => 'Password update failed. Please try again.'], 'updatePassword');
        }
    }

    /**
     * Delete the user's profile image.
     */
    public function deleteProfileImage(Request $request): RedirectResponse
    {
        try {
            $user = Auth::user();
            $this->profileService->deleteProfileImage($user, $request);

            return back()->with('success', 'Profile image deleted successfully.');

        } catch (\Exception $e) {
            \Log::error('Profile image deletion failed', [
                'user_id' => Auth::id(),
                'error_class' => $e::class,
            ]);

            return back()->withErrors(['error' => 'Failed to delete profile image.']);
        }
    }
}
