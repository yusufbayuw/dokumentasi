<?php
namespace App\Http\Controllers;

use App\Models\IpAuditRun;
use App\Services\IpAuditService;
use App\Services\IpAuditIntelligence;
use Illuminate\Http\Request;
use App\Exports\IpAuditWorkbook;
use App\Services\IpAuditPdfReport;

class IpAuditReportController extends Controller
{
    public function __invoke(Request $request, IpAuditRun $run, string $format)
    {
        abort_unless(IpAuditService::canView(auth()->user()), 403);
        abort_unless($run->status === 'completed', 409);
        $request->validate(['baseline' => ['nullable', 'integer', 'min:1']]);
        $baseline = app(IpAuditIntelligence::class)->baseline($run, $request->filled('baseline') ? (int) $request->input('baseline') : null);
        abort_if($request->filled('baseline') && ! $baseline, 422, 'Audit pembanding tidak sesuai.');
        $name = 'audit-ip-'.$run->id.($baseline ? '-vs-'.$baseline->id : '');
        if ($format === 'xlsx') {
            $path = tempnam(storage_path('app'), 'ip-audit-');
            abort_if($path === false, 500);
            try {
                (new IpAuditWorkbook($run, $baseline))->write($path);
                return response()->download($path, $name.'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control'=>'private, no-store'])->deleteFileAfterSend(true);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }
        abort_unless($format === 'pdf', 404);
        return response(app(IpAuditPdfReport::class)->render($run, $baseline), 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="'.$name.'.pdf"','Cache-Control'=>'private, no-store']);
    }
}
