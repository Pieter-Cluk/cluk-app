{{-- An invoice made before the app (or in another program) that is still open: the app follows payment and late-payment interest. --}}
<x-layouts.app :title="__('finance.earlier.title')">
    <div class="pagehead"><div>
        <div class="kicker"><a href="{{ route('finance.index') }}">{{ mb_strtoupper(__('nav.items.preinvoice')) }}</a></div>
        <h1>{{ __('finance.earlier.title') }}</h1>
        <p class="muted">{{ __('finance.earlier.intro') }}</p>
    </div></div>
    @include('partials.flash')
    <form method="post" action="{{ route('finance.earlier.store') }}" enctype="multipart/form-data" class="stack">@csrf
        <section class="card">
            <div class="form-grid">
                <label class="field"><span>{{ __('finance.direct.customer') }}</span>
                    <select data-pick name="company_id" required><option value="">—</option>@foreach ($companies as $c)<option value="{{ $c->id }}" @selected((string) old('company_id') === (string) $c->id)>{{ $c->name }}</option>@endforeach</select></label>
                <label class="field"><span>{{ __('finance.direct.module') }}</span>
                    <select name="module" required>@foreach (\App\Models\Finance\PreInvoice::MODULES as $m)<option value="{{ $m }}" @selected(old('module', 'dryhire') === $m)>{{ __('finance.modules.'.$m) }}</option>@endforeach</select></label>
                <label class="field"><span>{{ __('finance.earlier.number') }}</span><input name="invoice_number" maxlength="40" required value="{{ old('invoice_number') }}" placeholder="INV-1104"></label>
                <label class="field"><span>{{ __('finance.direct.po') }}</span><input name="po_number" maxlength="60" value="{{ old('po_number') }}"></label>
                <label class="field"><span>{{ __('finance.earlier.date') }}</span><input type="date" name="invoice_date" required value="{{ old('invoice_date') }}"></label>
                <label class="field"><span>{{ __('finance.earlier.due') }}</span><input type="date" name="due_date" required value="{{ old('due_date') }}"></label>
                <label class="field span-2"><span>{{ __('finance.direct.description') }}</span><input name="description" maxlength="255" required value="{{ old('description') }}" placeholder="{{ __('finance.earlier.description_hint') }}"></label>
            </div>
        </section>
        <section class="card">
            <div class="form-grid form-grid-3">
                <label class="field"><span>{{ __('finance.earlier.net') }}</span><input type="number" step="0.01" min="0" name="net" required value="{{ old('net') }}"></label>
                <label class="field"><span>{{ __('finance.earlier.vat') }}</span><input type="number" step="0.01" min="0" name="vat" required value="{{ old('vat', '0') }}"></label>
                <label class="field"><span>{{ __('finance.earlier.vat_code') }}</span><input name="vat_code" maxlength="20" value="{{ old('vat_code') }}" placeholder="0% · 46/GO"></label>
                <label class="field"><span>{{ __('finance.earlier.paid') }}</span><input type="number" step="0.01" min="0" name="paid" value="{{ old('paid', '0') }}"><small>{{ __('finance.earlier.paid_hint') }}</small></label>
                <label class="field span-2"><span>{{ __('finance.earlier.pdf') }}</span><input type="file" name="pdf" accept="application/pdf"><small>{{ __('finance.earlier.pdf_hint') }}</small></label>
            </div>
        </section>
        <div class="form-actions"><button class="primary" type="submit">{{ __('finance.earlier.save') }}</button><a class="btn btn-ghost" href="{{ route('finance.index') }}">{{ __('finance.earlier.cancel') }}</a></div>
    </form>
</x-layouts.app>
