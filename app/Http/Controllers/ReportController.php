<?php

namespace App\Http\Controllers;

use App\Services\Reports\Period;
use App\Services\Reports\Reports;
use App\Support\InLocale;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Reports for managers (right reports.view): on screen with a period filter, and as a PDF in the CLUK house style. */
class ReportController extends Controller
{
    public function index(): View
    {
        return view('reports.index', ['keys' => Reports::KEYS]);
    }

    public function show(Request $request, string $report): View
    {
        abort_unless(in_array($report, Reports::KEYS, true), 404);
        $p = Period::fromRequest($request);

        return view('reports.show', ['key' => $report, 'p' => $p, 'r' => Reports::build($report, $p)]);
    }

    public function pdf(Request $request, string $report): Response
    {
        abort_unless(in_array($report, Reports::KEYS, true), 404);
        $p = Period::fromRequest($request);
        $html = InLocale::run(app()->getLocale(), fn () => view('reports.pdf', [
            'key' => $report, 'p' => $p, 'r' => Reports::build($report, $p), 'by' => $request->user(),
            'logo' => is_file($f = public_path('images/cluk-logo.png')) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($f)) : null,
        ])->render());

        $o = new Options;
        $o->set('isRemoteEnabled', false);
        $o->set('isPhpEnabled', false);
        $o->set('defaultFont', 'DejaVu Sans');
        $o->setChroot(public_path());
        $o->set('tempDir', storage_path('framework/cache'));
        $o->set('fontCache', storage_path('framework/cache'));
        $pdf = new Dompdf($o);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $name = 'CLUK-'.__('reports.'.$report.'.file').'-'.$p->from->format('Ymd').'-'.$p->to->format('Ymd').'.pdf';

        return response((string) $pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '-', $name).'"',
        ]);
    }
}
