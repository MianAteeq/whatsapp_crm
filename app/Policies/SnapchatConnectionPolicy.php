<?php

namespace App\Policies;

use App\Models\SnapchatConnection;
use App\Models\User;

class SnapchatConnectionPolicy
{
    public function create(User $user): bool
    {
        return (int) $user->tenant_id > 0;
    }

    public function update(User $user, SnapchatConnection $connection): bool
    {
        return $this->create($user) && (int) $user->tenant_id === (int) $connection->tenant_id;
    }

    public function delete(User $user, SnapchatConnection $connection): bool
    {
        return $this->update($user, $connection);
    }
}
