<?php

namespace App\Broadcasting;

use App\Models\User;

/**
 * Autorizacao do canal privado de uma escola.
 *
 * Fica em classe propria para ser testavel sem subir o broadcaster.
 */
class SchoolChannel
{
    /**
     * So entra no canal quem pertence aquela escola.
     */
    public function join(User $user, int|string $schoolId): bool
    {
        return $user->school_id !== null && (int) $user->school_id === (int) $schoolId;
    }
}
