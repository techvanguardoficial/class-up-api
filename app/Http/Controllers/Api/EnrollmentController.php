<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;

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

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => ['required', $this->existsInSchool('students')],
            'classroom_id' => ['required', $this->existsInSchool('classrooms')],
            'status' => 'string',
            'year' => 'required|integer',
        ]);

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
            'status' => 'string',
            'year' => 'integer',
        ]);

        $enrollment->update($validated);
        return response()->json($enrollment);
    }

    public function destroy(Enrollment $enrollment)
    {
        $enrollment->delete();
        return response()->json(null, 204);
    }
}
