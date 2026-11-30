<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Traits\EnforcesSchoolAccess;
use App\Traits\PaginatesRequests;
use Illuminate\Http\Request;

class ClassroomController extends Controller
{
    use PaginatesRequests;
    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        return response()->json(
            Classroom::with('instructor:id,name')->paginate($this->perPage($request))
        );
    }

    /**
     * Cria a turma na escola do usuario autenticado.
     *
     * school_id nunca vem do cliente: antes era exigido no corpo e apenas
     * validado contra a tabela schools, o que permitia criar turma na
     * escola de outro. Quem preenche e o trait BelongsToSchool.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'capacity' => 'required|integer|min:1',
            'instructor_id' => ['nullable', $this->existsInSchool('instructors')],
            'year' => 'nullable|integer',
            'shift' => 'nullable|string|max:50',
            'level' => 'nullable|string|max:255',
        ]);

        $classroom = Classroom::create($validated);

        return response()->json($classroom, 201);
    }

    public function show(Classroom $classroom)
    {
        return response()->json($classroom->load('instructor:id,name'));
    }

    /**
     * Atualiza a turma. school_id tambem fica fora daqui: aceita-lo
     * permitia mover a turma, com matriculas e notas, para outra escola.
     */
    public function update(Request $request, Classroom $classroom)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'capacity' => 'sometimes|integer|min:1',
            'instructor_id' => ['sometimes', 'nullable', $this->existsInSchool('instructors')],
            'year' => 'sometimes|integer',
            'shift' => 'sometimes|string|max:50',
            'level' => 'sometimes|string|max:255',
        ]);

        $classroom->update($validated);

        return response()->json($classroom);
    }

    public function destroy(Classroom $classroom)
    {
        $classroom->delete();

        return response()->json(null, 204);
    }
}
