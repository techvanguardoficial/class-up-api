<?php

namespace App\Traits;

use App\Models\Student;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;

/**
 * Helpers de autorização para recursos pertencentes a uma escola (tenant).
 *
 * Usado pelos controllers de API para garantir que o usuário autenticado
 * só acesse registros da própria escola, e que operações administrativas
 * exijam o papel de admin.
 */
trait EnforcesSchoolAccess
{
    /**
     * Interrompe a requisição com uma resposta JSON de erro.
     */
    protected function denyAccess(string $message = 'Acesso negado.', int $status = 403): void
    {
        throw new HttpResponseException(
            response()->json(['message' => $message], $status)
        );
    }

    /**
     * Retorna a escola do usuário autenticado, negando acesso se não houver.
     */
    protected function currentSchoolId(): int
    {
        $user = Auth::user();

        if (! $user) {
            $this->denyAccess('Não autenticado.', 401);
        }

        if (! $user->school_id) {
            $this->denyAccess('Usuário não está vinculado a nenhuma escola.');
        }

        return (int) $user->school_id;
    }

    /**
     * Exige que o usuário autenticado seja admin da própria escola.
     */
    protected function requireSchoolAdmin(): void
    {
        $this->currentSchoolId();

        if (Auth::user()->role !== 'admin') {
            $this->denyAccess();
        }
    }

    /**
     * Exige que o registro pertença à escola do usuário autenticado.
     */
    protected function requireSameSchool(?int $schoolId): void
    {
        if ($schoolId === null || $schoolId !== $this->currentSchoolId()) {
            $this->denyAccess();
        }
    }

    /**
     * Exige que o aluno vinculado ao registro pertença à escola do usuário.
     *
     * Usado por recursos que não possuem school_id próprio (payments,
     * student_payment_plans) e dependem do aluno para isolamento.
     */
    protected function requireStudentInSchool(?int $studentId): void
    {
        $belongs = $studentId !== null && Student::withoutGlobalScopes()
            ->whereKey($studentId)
            ->where('school_id', $this->currentSchoolId())
            ->exists();

        if (! $belongs) {
            $this->denyAccess();
        }
    }
}
