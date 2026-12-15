<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Finance\PreInvoice;
use App\Services\Afrit6\Pricing;
use App\Services\Finance\PreInvoices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Finance › Earlier invoice: an invoice made before the app (or in another program) that is still open.
 * Registered here, the app follows the payment, the reminders and the late-payment interest.
 */
class EarlierInvoiceController extends Controller
{
    public function create(): View
    {
        return view('finance.earlier', ['companies' => Company::where('is_customer', true)->orderBy('name')->get(['id', 'name'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'module' => ['required', Rule::in(PreInvoice::MODULES)],
            'invoice_number' => ['required', 'string', 'max:40', Rule::unique('pre_invoices', 'invoice_number')],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:invoice_date'],
            'description' => ['required', 'string', 'max:255'],
            'po_number' => ['nullable', 'string', 'max:60'],
            'net' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'vat' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'paid' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'vat_code' => ['nullable', 'string', 'max:20'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        $cents = fn ($v) => (int) round((float) str_replace(',', '.', (string) ($v ?? 0)) * 100);
        $net = $cents($d['net']);
        $vat = $cents($d['vat']);
        $pdf = $request->file('pdf')?->store('earlier-invoices', 'local');
        $pf = PreInvoices::registerEarlier([
            'company_id' => (int) $d['company_id'], 'module' => $d['module'], 'invoice_number' => trim($d['invoice_number']),
            'invoice_date' => Carbon::parse($d['invoice_date']), 'due_date' => Carbon::parse($d['due_date']), 'description' => $d['description'],
            'po_number' => $d['po_number'] ?? null, 'net_cents' => $net, 'vat_cents' => $vat, 'gross_cents' => $net + $vat, 'paid_cents' => $cents($d['paid'] ?? 0),
            'vat_code' => $d['vat_code'] ?? null, 'original_pdf' => $pdf,
        ], $request->user());

        return redirect()->route('finance.index', ['pf' => $pf->id, 'f' => $pf->isOverdue() ? 'late' : 'sent'])->with('status', __('finance.earlier.saved', ['number' => $pf->invoice_number]));
    }

    /** The PDF as it was sent to the customer. */
    public function original(PreInvoice $pf): StreamedResponse
    {
        abort_unless($pf->original_pdf && Storage::disk('local')->exists($pf->original_pdf), 404);

        return Storage::disk('local')->download($pf->original_pdf, $pf->invoice_number.'.pdf');
    }

    /** A part payment came in: what is still open goes down, and so does the interest from now on. */
    public function partPayment(Request $request, PreInvoice $pf): RedirectResponse
    {
        abort_unless($pf->status === 'sent', 409);
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:9999999']]);
        $amount = (int) round((float) str_replace(',', '.', (string) $d['amount']) * 100);
        abort_if($amount > $pf->openCents(), 422);
        // Interest up to today is on the old open amount: with monthly interest, invoice that part first.
        if (($r = $pf->reminder) && $r->decision === 'monthly' && $r->interest_until && today()->gt($r->interest_until)) {
            PreInvoices::followUp($r, today(), $request->user());
        }
        $pf->update(['paid_cents' => $pf->paid_cents + $amount]);
        AuditLog::record('finance.part_payment', $pf, ['amount' => Pricing::eur($amount), 'open' => Pricing::eur($pf->openCents())], $request->user());
        if ($pf->openCents() === 0) {
            PreInvoices::paid($pf->fresh(), $request->user());
        }

        return back()->with('status', __('finance.part.saved', ['open' => Pricing::eur($pf->fresh()->openCents())]));
    }
}
