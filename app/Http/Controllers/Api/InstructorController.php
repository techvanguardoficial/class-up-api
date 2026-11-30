<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Instructor;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class InstructorController extends Controller
{
    use EnforcesSchoolAccess;

    /**
     * E-mail unico dentro da escola, como manda o indice da tabela.
     *
     * A regra antiga era montada a mao com o school_id no lugar do id a
     * ignorar (`unique:instructors,email,{school_id},school_id`): ela
     * mandava ignorar todas as linhas da propria escola, nunca acusava
     * duplicado e deixava o indice unique(school_id,email) estourar como
     * 500. No update virava uma regra global, que colidia com instrutor
     * de outra escola -- vazando a existencia dele e barrando um
     * cadastro legitimo.
     */
    private function uniqueEmailRule(?Instructor $instructor = null): Unique
    {
        $rule = Rule::unique('instructors', 'email')
            ->where(fn ($query) => $query->where('school_id', $this->currentSchoolId()));

        return $instructor ? $rule->ignore($instructor->id) : $rule;
    }

    /**
     * List all instructors for the authenticated user's school.
     */
    public function index(Request $request)
    {
        $schoolId = $request->user()->school_id;

        $instructors = Instructor::where('school_id', $schoolId)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $instructors]);
    }

    /**
     * Create a new instructor.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', $this->uniqueEmailRule()],
            'phone' => 'nullable|string|max:20',
            'qualification' => 'nullable|string|max:255',
            'active' => 'boolean',
        ]);

        $instructor = Instructor::create([
            'school_id' => $request->user()->school_id,
            ...$validated,
        ]);

        return response()->json($instructor, Response::HTTP_CREATED);
    }

    /**
     * Get a specific instructor.
     */
    public function show(Instructor $instructor)
    {
        return response()->json($instructor);
    }

    /**
     * Update an instructor.
     */
    public function update(Request $request, Instructor $instructor)
    {
        $validated = $request->validate([
            'name' => 'string|max:255',
            'email' => ['sometimes', 'email', 'max:255', $this->uniqueEmailRule($instructor)],
            'phone' => 'nullable|string|max:20',
            'qualification' => 'nullable|string|max:255',
            'active' => 'boolean',
        ]);

        $instructor->update($validated);
        return response()->json($instructor);
    }

    /**
     * Delete an instructor.
     */
    public function destroy(Instructor $instructor)
    {
        $instructor->delete();
        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
