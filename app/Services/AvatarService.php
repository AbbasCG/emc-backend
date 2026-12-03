<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The ONE way an account's profile photo is replaced (users.avatar, public disk, folder `avatars`). Used by the account profile
 * (POST /api/profile/avatar) and by the ambassador profile (POST /api/ambassador/profile/photo), so the file validation and the
 * storage are identical and there is no second photo store.
 */
final class AvatarService
{
    /** Server-side file validation: a real image of an allowed type, at most 3 MB. */
    public const RULES = ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'];

    /** The same file rules for a photo that is optional (a form that may be submitted without one). */
    public const OPTIONAL_RULES = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'];

    /** Stores a photo in the avatar folder and returns its path (the caller saves it on the account, or deletes it if its own write fails). */
    public static function store(UploadedFile $file): string
    {
        return $file->store('avatars', 'public');
    }

    /** Stores the new photo, deletes the previous one, saves the path on the account, and returns the public URL. */
    public static function replace(User $user, UploadedFile $file): string
    {
        if ($user->avatar) {
            Storage::disk('public')->delete($user->avatar);
        }

        $path = self::store($file);
        $user->update(['avatar' => $path]);

        return Storage::disk('public')->url($path);
    }
}
