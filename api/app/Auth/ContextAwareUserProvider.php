<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ContextAwareUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, string $model)
    {
        parent::__construct($hasher, $model);
    }

    public function retrieveById($identifier)
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('User resolution requires an open database transaction.');
        }

        $context = DB::selectOne("select app.current_uuid('app.user_id') as user_id");
        if (! isset($context->user_id) || (string) $context->user_id !== (string) $identifier) {
            throw new RuntimeException('User resolution requires app.user_id to match the session user.');
        }

        return parent::retrieveById($identifier);
    }
}
