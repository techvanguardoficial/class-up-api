<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Grade;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class GradeController extends Controller
{
    use PaginatesRequests;

    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        $query = Grade::with(['enrollment', 'subject']);

        if ($request->filled('enrollment_id')) {
            $query->where('enrollment_id', $request->query('enrollment_id'));
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->query('subject_id'));
        }

        return response()->json($query->paginate($this->perPage($request)));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'enrollment_id' => ['required', $this->existsInSchool('enrollments')],
            'subject_id' => ['required', $this->existsInSchool('subjects')],
            'period' => 'required|string|max:100',
            'value' => 'required|numeric|min:0',
            'weight' => 'nullable|numeric|min:0',
        ]);

        // A mesma nota, no mesmo periodo e disciplina, era lancada quantas
        // vezes se clicasse, e cada duplicata entrava na media.
        $duplicate = Grade::where('enrollment_id', $validated['enrollment_id'])
            ->where('subject_id', $validated['subject_id'])
            ->where('period', $validated['period'])
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'period' => ['Ja existe nota desta disciplina neste periodo para esta matricula. Edite a nota existente.'],
            ]);
        }

        $grade = Grade::create($validated);
        return response()->json($grade, 201);
    }

    public function show(Grade $grade)
    {
        return response()->json($grade->load(['enrollment', 'subject']));
    }

    public function update(Request $request, Grade $grade)
    {
        $validated = $request->validate([
            'enrollment_id' => ['sometimes', $this->existsInSchool('enrollments')],
            'subject_id' => ['sometimes', $this->existsInSchool('subjects')],
            'period' => 'sometimes|string|max:100',
            'value' => 'sometimes|numeric|min:0',
            'weight' => 'nullable|numeric|min:0',
        ]);

        $clash = Grade::where('enrollment_id', $validated['enrollment_id'] ?? $grade->enrollment_id)
            ->where('subject_id', $validated['subject_id'] ?? $grade->subject_id)
            ->where('period', $validated['period'] ?? $grade->period)
            ->whereKeyNot($grade->id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'period' => ['Ja existe nota desta disciplina neste periodo para esta matricula.'],
            ]);
        }

        $grade->update($validated);
        return response()->json($grade);
    }

    public function destroy(Grade $grade)
    {
        $grade->delete();
        return response()->json(null, 204);
    }
}
