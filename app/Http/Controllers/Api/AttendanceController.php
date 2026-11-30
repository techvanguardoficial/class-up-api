<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Events\AttendanceRecorded;
use App\Models\Attendance;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;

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

    public function store(Request $request)
    {
        $validated = $request->validate([
            'class_session_id' => ['required', $this->existsInSchool('class_sessions')],
            'student_id' => ['required', $this->existsInSchool('students')],
            'date' => 'required|date',
            'status' => 'required|string',
        ]);

        $attendance = Attendance::create($validated);

        // Painel ao vivo da escola (canal privado school.{id}).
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
            'date' => 'date',
            'status' => 'string',
        ]);

        $attendance->update($validated);

        AttendanceRecorded::dispatch($attendance);

        return response()->json($attendance);
    }

    public function destroy(Attendance $attendance)
    {
        $attendance->delete();
        return response()->json(null, 204);
    }
}
