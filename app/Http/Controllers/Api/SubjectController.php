<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Traits\PaginatesRequests;
use Illuminate\Http\Request;

class SubjectController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request)
    {
        return response()->json(Subject::orderBy('name')->paginate($this->perPage($request)));
    }

    /**
     * school_id nao vem do cliente, pelo mesmo motivo das turmas: era
     * exigido no corpo e apenas conferido contra a tabela schools, o que
     * permitia criar materia na escola de outro -- e obrigava a tela a
     * mandar um campo que ela nao tem por que conhecer. Quem preenche e
     * o trait BelongsToSchool.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $subject = Subject::create($validated);

        return response()->json($subject, 201);
    }

    public function show(Subject $subject)
    {
        return response()->json($subject);
    }

    public function update(Request $request, Subject $subject)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $subject->update($validated);

        return response()->json($subject);
    }

    public function destroy(Subject $subject)
    {
        $subject->delete();

        return response()->json(null, 204);
    }
}
