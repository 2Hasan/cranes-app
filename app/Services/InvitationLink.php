<?php

namespace App\Services;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Password;

class InvitationLink
{
    /**
     * Creates a one-time link where the user chooses their own password.
     * The link expires after the period set in config('auth.passwords.users.expire').
     */
    public function for(User $user): string
    {
        $token = Password::broker()->createToken($user);

        return Filament::getPanel('admin')->getResetPasswordUrl($token, $user);
    }

    /**
     * Browser script that tries to copy the link to the clipboard. It can fail (for example on a
     * page that is not served over HTTPS), so the link is always shown in the notification too.
     */
    public function copyScript(string $link): string
    {
        $encodedLink = json_encode($link);

        return "(async () => { try { await navigator.clipboard.writeText({$encodedLink}); } catch (error) {} })();";
    }
}
