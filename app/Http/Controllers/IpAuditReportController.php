<?php
namespace App\Http\Controllers;

use App\Models\IpAuditRun;
use App\Services\IpAuditService;
use App\Exports\IpAuditWorkbook;
use App\Services\IpAuditPdfReport;

class IpAuditReportController extends Controller
{
    public function __invoke(IpAuditRun $run, string $format)
    {
        abort_unless(IpAuditService::canView(auth()->user()), 403);
        abort_unless($run->status === 'completed', 409);
        $name = 'audit-ip-'.$run->id;
        if ($format === 'xlsx') {
            $path = tempnam(storage_path('app'), 'ip-audit-');
            abort_if($path === false, 500);
            try {
                (new IpAuditWorkbook($run))->write($path);
                return response()->download($path, $name.'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control'=>'private, no-store'])->deleteFileAfterSend(true);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }
        abort_unless($format === 'pdf', 404);
        return response(app(IpAuditPdfReport::class)->render($run), 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="'.$name.'.pdf"','Cache-Control'=>'private, no-store']);
    }
}
