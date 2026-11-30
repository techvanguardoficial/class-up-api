<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Grade;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;

class GradeController extends Controller
{
    use EnforcesSchoolAccess;

    public function index()
    {
        return response()->json(Grade::with(['enrollment', 'subject'])->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'enrollment_id' => ['required', $this->existsInSchool('enrollments')],
            'subject_id' => ['required', $this->existsInSchool('subjects')],
            'period' => 'required|string',
            'value' => 'required|numeric',
            'weight' => 'numeric',
        ]);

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
            'period' => 'string',
            'value' => 'numeric',
            'weight' => 'numeric',
        ]);

        $grade->update($validated);
        return response()->json($grade);
    }

    public function destroy(Grade $grade)
    {
        $grade->delete();
        return response()->json(null, 204);
    }
}
