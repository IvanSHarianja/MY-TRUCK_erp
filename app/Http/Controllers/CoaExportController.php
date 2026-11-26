<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\Import\CoaSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Export Daftar Akun (COA) ke Excel — format yang sama dipakai Import Update COA. */
class CoaExportController extends Controller
{
    public function __invoke(Request $request, Company $tenant, CoaSyncService $service): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user && $user->canAccessTenant($tenant), 403, 'Anda tidak memiliki akses ke PT ini.');

        $writer = new Xlsx($service->export($tenant->id));
        $name = 'COA-' . Str::slug($tenant->name) . '-' . now()->format('Ymd') . '.xlsx';

        return new StreamedResponse(fn () => $writer->save('php://output'), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control'       => 'max-age=0',
        ]);
    }
}
