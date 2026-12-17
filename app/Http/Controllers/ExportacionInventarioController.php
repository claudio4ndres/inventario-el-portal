<?php

namespace App\Http\Controllers;

use App\Services\ExportacionInventarioService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Descarga del inventario completo en Excel (solo administrador). */
class ExportacionInventarioController extends Controller
{
    public function __invoke(ExportacionInventarioService $servicio): BinaryFileResponse
    {
        $nombre = 'inventario_el_portal_'.now()->format('Y-m-d_Hi').'.xlsx';

        return response()->download($servicio->generar(), $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
