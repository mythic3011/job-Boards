<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\ProfileImageService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public function __construct(
        private readonly ProfileImageService $profileImageService
    ) {}

    /**
     * Update the user's profile information.
     */
    public function update(User $user, array $input): void
    {
        $rules = [
            'nickname' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users')->ignore($user->id),
            ],
            'profile_image' => [
                'nullable',
                'image',
                'max:2048',
                'mimetypes:'.implode(',', ProfileImageService::ALLOWED_MIME_TYPES),
            ],
        ];

        $emailChanged = strcasecmp(trim((string) ($input['email'] ?? '')), trim((string) $user->email)) !== 0;
        if ($emailChanged) {
            $rules['current_password'] = ['required', 'string'];
        }

        $validator = Validator::make($input, $rules);
        $validator->after(function ($validator) use ($user, $input, $emailChanged): void {
            if ($validator->errors()->isNotEmpty() || ! $emailChanged) {
                return;
            }

            if (! Hash::check((string) ($input['current_password'] ?? ''), $user->password)) {
                $validator->errors()->add(
                    'current_password',
                    'The provided password does not match your current password.',
                );
            }
        });
        $validator->validateWithBag('updateProfileInformation');

        $oldPath = $user->profile_image_path;
        $newPath = null;

        if (isset($input['profile_image']) && $input['profile_image']->isValid()) {
            $newPath = $this->profileImageService->storeImage($input['profile_image']);
        }

        try {
            $user->forceFill([
                'nickname' => $input['nickname'],
                'email' => $input['email'],
                'profile_image_path' => $newPath ?? $user->profile_image_path,
            ])->save();
        } catch (\Throwable $e) {
            if ($newPath) {
                $this->profileImageService->deleteImage($newPath);
            }

            throw $e;
        }

        if ($newPath && $oldPath) {
            $this->profileImageService->deleteImage($oldPath);
        }
    }
}
