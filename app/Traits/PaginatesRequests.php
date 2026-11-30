<?php

namespace App\Traits;

use Illuminate\Http\Request;

/**
 * Tamanho de pagina para as listagens da API.
 *
 * As listagens devolviam a tabela inteira da escola; com o tempo isso
 * cresce sem limite (frequencia e notas sao as piores).
 */
trait PaginatesRequests
{
    protected int $defaultPerPage = 15;

    protected int $maxPerPage = 100;

    protected function perPage(Request $request): int
    {
        $perPage = $request->integer('per_page') ?: $this->defaultPerPage;

        return max(1, min($perPage, $this->maxPerPage));
    }
}
