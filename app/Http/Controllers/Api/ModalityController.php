<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Modality;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;

class ModalityController extends Controller
{
    use EnforcesSchoolAccess;

    /**
     * Modalidades de sistema (school_id nulo) sao compartilhadas entre as
     * escolas: ficam visiveis para todas, mas nenhuma pode alterar ou
     * apagar - o global scope do model as inclui na leitura.
     */
    private function denyOnSystemRecord(Modality $modality): void
    {
        if ($modality->school_id === null) {
            $this->denyAccess('Modalidade de sistema nao pode ser alterada.');
        }

        $this->requireSameSchool($modality->school_id);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(Modality::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        // school_id vem do usuario autenticado (BelongsToSchool), nunca do
        // payload: antes era possivel criar modalidade para outra escola.
        $validated['school_id'] = $this->currentSchoolId();

        $modality = Modality::create($validated);

        return response()->json($modality, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Modality $modality)
    {
        return response()->json($modality);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Modality $modality)
    {
        $this->denyOnSystemRecord($modality);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'nullable|string',
        ]);

        $modality->update($validated);

        return response()->json($modality);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Modality $modality)
    {
        $this->denyOnSystemRecord($modality);

        $modality->delete();

        return response()->json(null, 204);
    }
}
