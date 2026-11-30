<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

use App\Models\SchoolType;

/**
 * Catalogo global de tipos de escola, compartilhado por todos os tenants.
 *
 * Exposto apenas para leitura: a tabela nao tem school_id, e as rotas de
 * escrita permitiam que qualquer usuario autenticado criasse, editasse ou
 * apagasse entradas que afetam todas as escolas. O conteudo e mantido pelo
 * SchoolTypeSeeder.
 */
class SchoolTypeController extends Controller
{
    public function index()
    {
        return response()->json(SchoolType::all());
    }

    public function show(SchoolType $schoolType)
    {
        return response()->json($schoolType);
    }
}
