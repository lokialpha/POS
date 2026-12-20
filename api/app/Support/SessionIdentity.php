<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class SessionIdentity
{
    public static function userId(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $userId = $request->session()->get(Auth::guard('web')->getName());

        return is_string($userId) && $userId !== '' ? $userId : null;
    }
}
