<?php

namespace App\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class PlatformGateway
{
    /**
     * Database role app_superadmin is not enough. The session user must be an active platform admin.
     */
    public function authorize(string $actorId): void
    {
        DB::select('select set_config(?, ?, true)', ['app.user_id', $actorId]);

        $allowed = DB::selectOne(
            'select app.platform_admin_active(?::uuid) as ok',
            [$actorId],
        );

        if (! ($allowed->ok ?? false)) {
            throw new AuthorizationException('Forbidden.');
        }
    }

    public function audit(string $actorId, string $action, string $subjectType, ?string $subjectId = null): void
    {
        DB::table('platform_audit_events')->insert([
            'actor_user_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'occurred_at' => now(),
        ]);
    }
}
