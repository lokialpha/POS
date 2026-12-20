<?php

namespace App\Http\Controllers;

use App\Services\EmailDirectory;
use App\Services\LoginVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AccountController extends Controller
{
    private function digest(string $password): string
    {
        abort_if(strlen($password) > 72 || str_contains($password, "\0") || trim($password) === '', 422);

        return Hash::make($password);
    }

    public function staff(Request $request): JsonResponse
    {
        abort_unless(DB::selectOne('select app.business_role() as role')->role === 'owner', 403);
        $data = $request->validate([
            'branch' => 'required|uuid', 'role' => 'required|in:manager,warehouse,cashier',
            'name' => 'required|string|max:100', 'email' => 'required|email:filter|max:254',
            'password' => 'required|string|min:12|max:64|confirmed',
        ]);
        $result = DB::selectOne('select app.add_employee(?,?,?,?,?) as ok', [
            $data['branch'], $data['role'], $data['name'], strtolower($data['email']), $this->digest($data['password']),
        ]);
        abort_unless($result->ok, 409);

        return response()->json(['ok' => true]);
    }

    public function password(Request $request, LoginVerifier $verifier, EmailDirectory $emails): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|max:254', 'current_password' => 'required|string|max:512',
            'password' => 'required|string|min:12|max:64|confirmed|different:current_password',
            'membership' => 'sometimes|required|uuid',
        ]);
        $target = $data['membership'] ?? null;
        if ($target) {
            abort_if(config('app.role') === 'platform' || $request->user()->change_required, 403);
            abort_unless(DB::selectOne('select app.business_role() as role')->role === 'owner', 403);
        }
        $auth = $verifier->verify(strtolower($data['email']), $data['current_password']);
        abort_unless($auth['ok'] && $auth['email'] && $emails->userIdForVerifiedEmail($auth['email']) === $request->user()->id,
            $auth['status'] === 429 ? 429 : 422);
        $result = DB::selectOne('select app.set_password(?,?,?) as ok', [
            $target, $this->digest($data['password']), $request->session()->get('credential_version', 0),
        ]);
        abort_unless($result->ok, 403);
        if (! $target) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }
}
