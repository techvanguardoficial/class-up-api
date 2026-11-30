<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class CertificateController extends Controller
{
    use PaginatesRequests;

    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        return response()->json(
            Certificate::with(['student', 'template'])
                ->orderByDesc('issue_date')
                ->paginate($this->perPage($request))
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => ['required', $this->existsInSchool('students')],
            'template_id' => ['required', $this->existsInSchool('certificate_templates')],
            'course_name' => 'required|string',
            'instructor_name' => 'required|string',
            'issue_date' => 'required|date',
        ]);

        $validated['code'] = Str::upper(Str::random(10));

        $certificate = Certificate::create($validated);

        // Consumo do mes para o limite do plano (gerar_certificados).
        $request->user()->subscription?->incrementFeatureUsage('gerar_certificados');

        return response()->json($certificate, Response::HTTP_CREATED);
    }

    public function show(Certificate $certificate)
    {
        return response()->json($certificate->load(['student', 'template']));
    }

    public function destroy(Certificate $certificate)
    {
        $certificate->delete();
        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
