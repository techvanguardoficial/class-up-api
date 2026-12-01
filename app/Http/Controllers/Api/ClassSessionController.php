<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassSession;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class ClassSessionController extends Controller
{
    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        $user = $request->user();
        $query = ClassSession::with('instructor', 'classroom');

        // Filter by school
        $query->where('school_id', $user->school_id);

        // If user is not admin, only show classes that their dependents are enrolled in
        if ($user->role !== 'admin') {
            $query->whereHas('classroom.enrollments', function ($q) use ($user) {
                $q->whereHas('student.guardians', function ($sq) use ($user) {
                    // Show classes where the student is a dependent of this user
                    $sq->where('user_id', $user->id);
                });
            });
        }

        if ($request->has('classroom_id')) {
            $query->where('classroom_id', $request->query('classroom_id'));
        }

        if ($request->has('instructor_id')) {
            $query->where('instructor_id', $request->query('instructor_id'));
        }

        if ($request->has('subject_id')) {
            $query->where('subject_id', $request->query('subject_id'));
        }

        $perPage = $request->per_page ?? 15;
        return response()->json($query->paginate($perPage));
    }

    /**
     * Normaliza os dias antes de validar: quem ja manda "Monday" continua
     * sendo aceito, em vez de receber um 422 por causa da caixa.
     */
    private function normalizeDaysInput(Request $request): void
    {
        if ($request->has('days')) {
            $request->merge(['days' => ClassSession::normalizeDays($request->input('days'))]);
        }
    }

    public function store(Request $request)
    {
        $this->normalizeDaysInput($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'classroom_id' => ['required', $this->existsInSchool('classrooms')],
            'instructor_id' => ['required', $this->existsInSchool('instructors')],
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'days' => 'required|array|min:1',
            'days.*' => ['string', Rule::in(ClassSession::DAYS)],
            'modality' => 'required|string',
            'color' => 'nullable|string',
        ]);

        $classSession = ClassSession::create($validated);
        return response()->json($classSession, Response::HTTP_CREATED);
    }

    public function show(ClassSession $classSession)
    {
        return response()->json($classSession);
    }

    public function update(Request $request, ClassSession $classSession)
    {
        $this->normalizeDaysInput($request);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'instructor_id' => ['sometimes', $this->existsInSchool('instructors')],
            'classroom_id' => ['sometimes', $this->existsInSchool('classrooms')],
            'start_time' => 'date_format:H:i',
            'end_time' => 'date_format:H:i|after:start_time',
            'days' => 'array|min:1',
            'days.*' => ['string', Rule::in(ClassSession::DAYS)],
            'modality' => 'string',
            'color' => 'nullable|string',
        ]);

        $classSession->update($validated);
        return response()->json($classSession);
    }

    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $class = ClassSession::find($id);

        if (!$class) {
            return response()->json(['message' => 'Aula não encontrada'], 404);
        }

        if ($class->school_id !== $user->school_id) {
            return response()->json(['message' => 'Você não tem permissão para excluir esta aula'], 403);
        }

        $class->delete();
        return response()->json(null, Response::HTTP_NO_CONTENT);


    }
}
