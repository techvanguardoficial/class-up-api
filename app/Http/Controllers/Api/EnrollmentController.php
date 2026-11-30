<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\Enrollment;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EnrollmentController extends Controller
{
    use PaginatesRequests;

    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        $query = Enrollment::with(['student', 'classroom']);

        if ($request->has('classroom_id')) {
            $query->where('classroom_id', $request->query('classroom_id'));
        }

        if ($request->has('student_id')) {
            $query->where('student_id', $request->query('student_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json($query->paginate($this->perPage($request)));
    }

    /**
     * Matricula o aluno na turma.
     *
     * Duas regras que faltavam: a turma nao pode passar da capacidade, e
     * o mesmo aluno nao pode ser matriculado duas vezes na mesma turma
     * no mesmo ano. Uma matricula apagada e reaproveitada, para que
     * rematricular nao esbarre no indice unico.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => ['required', $this->existsInSchool('students')],
            'classroom_id' => ['required', $this->existsInSchool('classrooms')],
            'status' => 'nullable|in:active,locked,finished',
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $validated['status'] ??= 'active';

        $existing = Enrollment::withTrashed()
            ->where('student_id', $validated['student_id'])
            ->where('classroom_id', $validated['classroom_id'])
            ->where('year', $validated['year'])
            ->first();

        if ($existing && ! $existing->trashed()) {
            throw ValidationException::withMessages([
                'student_id' => ['Este aluno ja esta matriculado nesta turma neste ano.'],
            ]);
        }

        $this->requireVacancy($validated['classroom_id']);

        if ($existing) {
            $existing->restore();
            $existing->update(['status' => $validated['status']]);

            return response()->json($existing->fresh(), 201);
        }

        $enrollment = Enrollment::create($validated);

        return response()->json($enrollment, 201);
    }

    public function show(Enrollment $enrollment)
    {
        return response()->json($enrollment->load(['student', 'classroom', 'grades']));
    }

    public function update(Request $request, Enrollment $enrollment)
    {
        $validated = $request->validate([
            'student_id' => ['sometimes', $this->existsInSchool('students')],
            'classroom_id' => ['sometimes', $this->existsInSchool('classrooms')],
            'status' => 'sometimes|in:active,locked,finished',
            'year' => 'sometimes|integer|min:2000|max:2100',
        ]);

        $target = [
            'student_id' => $validated['student_id'] ?? $enrollment->student_id,
            'classroom_id' => $validated['classroom_id'] ?? $enrollment->classroom_id,
            'year' => $validated['year'] ?? $enrollment->year,
        ];

        $clash = Enrollment::where($target)
            ->whereKeyNot($enrollment->id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'student_id' => ['Este aluno ja esta matriculado nesta turma neste ano.'],
            ]);
        }

        // So checa vaga quando a matricula entra numa turma nova ou volta
        // a ocupar vaga: remanejar dentro da propria turma nao ocupa mais.
        $becomesActive = ($validated['status'] ?? $enrollment->status) === 'active'
            && ($enrollment->status !== 'active' || $target['classroom_id'] !== $enrollment->classroom_id);

        if ($becomesActive) {
            $this->requireVacancy($target['classroom_id']);
        }

        $enrollment->update($validated);

        return response()->json($enrollment);
    }

    public function destroy(Enrollment $enrollment)
    {
        $enrollment->delete();
        return response()->json(null, 204);
    }

    /**
     * Recusa a matricula quando a turma esta lotada.
     */
    private function requireVacancy(int $classroomId): void
    {
        $classroom = Classroom::find($classroomId);

        if ($classroom && ! $classroom->hasVacancy()) {
            throw ValidationException::withMessages([
                'classroom_id' => [
                    "Turma lotada: {$classroom->capacity} vagas, todas ocupadas.",
                ],
            ]);
        }
    }
}
