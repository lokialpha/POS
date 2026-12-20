<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class EmailDirectory
{
    public function userIdForVerifiedEmail(string $email): ?string
    {
        DB::select('select set_config(?, ?, true)', ['app.asserted_email', $email]);
        $row = DB::selectOne(
            'select user_id from user_emails where lower(email) = ?',
            [$email],
        );

        return isset($row->user_id) ? (string) $row->user_id : null;
    }
}
