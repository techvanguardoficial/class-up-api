<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Events\AttendanceRecorded;
use App\Models\Attendance;
use App\Models\ClassSession;
use App\Models\Enrollment;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    use PaginatesRequests;

    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        $query = Attendance::with(['classSession', 'student']);

        if ($request->filled('student_id')) {
            $query->where('student_id', $request->query('student_id'));
        }

        if ($request->filled('class_session_id')) {
            $query->where('class_session_id', $request->query('class_session_id'));
        }

        if ($request->filled('date')) {
            $query->whereDate('date', $request->query('date'));
        }

        return response()->json($query->orderByDesc('date')->paginate($this->perPage($request)));
    }

    /**
     * Lanca a presenca de um aluno numa aula.
     *
     * Passou a exigir que o aluno esteja matriculado na turma da aula --
     * antes dava para marcar presenca de qualquer aluno em qualquer aula
     * da escola -- e a reaproveitar o lancamento do mesmo aluno, aula e
     * dia, em vez de empilhar duplicatas que distorcem a frequencia.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'class_session_id' => ['required', $this->existsInSchool('class_sessions')],
            'student_id' => ['required', $this->existsInSchool('students')],
            'date' => 'required|date',
            'status' => 'required|in:present,absent,justified',
        ]);

        $this->requireEnrollmentInSession($validated['class_session_id'], $validated['student_id']);

        $existing = Attendance::withTrashed()
            ->where('class_session_id', $validated['class_session_id'])
            ->where('student_id', $validated['student_id'])
            ->whereDate('date', $validated['date'])
            ->first();

        if ($existing) {
            // Chamada refeita no mesmo dia corrige o lancamento.
            if ($existing->trashed()) {
                $existing->restore();
            }

            $existing->update(['status' => $validated['status']]);

            AttendanceRecorded::dispatch($existing);

            return response()->json($existing->fresh(), 200);
        }

        $attendance = Attendance::create($validated);

        AttendanceRecorded::dispatch($attendance);

        return response()->json($attendance, 201);
    }

    public function show(Attendance $attendance)
    {
        return response()->json($attendance->load(['classSession', 'student']));
    }

    public function update(Request $request, Attendance $attendance)
    {
        $validated = $request->validate([
            'class_session_id' => ['sometimes', $this->existsInSchool('class_sessions')],
            'student_id' => ['sometimes', $this->existsInSchool('students')],
            'date' => 'sometimes|date',
            'status' => 'sometimes|in:present,absent,justified',
        ]);

        $sessionId = $validated['class_session_id'] ?? $attendance->class_session_id;
        $studentId = $validated['student_id'] ?? $attendance->student_id;

        if (isset($validated['class_session_id']) || isset($validated['student_id'])) {
            $this->requireEnrollmentInSession($sessionId, $studentId);
        }

        $clash = Attendance::where('class_session_id', $sessionId)
            ->where('student_id', $studentId)
            ->whereDate('date', $validated['date'] ?? $attendance->date)
            ->whereKeyNot($attendance->id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'date' => ['Ja existe lancamento de frequencia deste aluno nesta aula nesta data.'],
            ]);
        }

        $attendance->update($validated);

        AttendanceRecorded::dispatch($attendance);

        return response()->json($attendance);
    }

    public function destroy(Attendance $attendance)
    {
        $attendance->delete();
        return response()->json(null, 204);
    }

    /**
     * Exige matricula ativa do aluno na turma a que a aula pertence.
     */
    private function requireEnrollmentInSession(int $classSessionId, int $studentId): void
    {
        $classroomId = ClassSession::whereKey($classSessionId)->value('classroom_id');

        if ($classroomId === null) {
            // Aula sem turma: nao ha matricula para conferir.
            return;
        }

        $enrolled = Enrollment::where('classroom_id', $classroomId)
            ->where('student_id', $studentId)
            ->where('status', 'active')
            ->exists();

        if (! $enrolled) {
            throw ValidationException::withMessages([
                'student_id' => ['O aluno nao esta matriculado na turma desta aula.'],
            ]);
        }
    }
}
