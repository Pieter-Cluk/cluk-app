<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\CompanyDetail;
use App\Models\ProductSales\SalesPackage;
use App\Models\ProductSales\SalesQuote;
use App\Services\ProductSales\SalesPicking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Warehouse › Sales picking: pick, pack and prepare sales orders; picking list, delivery note and package labels. */
class SalesPickingController extends Controller
{
    public function index(Request $request): View
    {
        return view('warehouse.sales-picking.index', SalesPicking::queue() + ['canWork' => $this->canWork($request)]);
    }

    public function show(Request $request, SalesQuote $quote): View
    {
        abort_unless(in_array($quote->status, ['confirmed', 'delivered'], true), 404);
        $quote->load(['lines.item', 'company.addresses', 'packages.contents', 'owner']);

        return view('warehouse.sales-picking.show', [
            'q' => $quote, 'lines' => SalesPicking::lines($quote), 'canWork' => $this->canWork($request) && $quote->status === 'confirmed' && ! $quote->prepared_at,
            'allIn' => $quote->allIn(), 'allPicked' => SalesPicking::allPicked($quote), 'addresses' => SalesPicking::addressChoices($quote),
        ]);
    }

    public function picked(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->guard($request);
        if ($request->boolean('all')) {
            $all = SalesPicking::lines($quote)->mapWithKeys(fn ($l) => [$l->id => SalesPicking::need($l)])->all();
            SalesPicking::setPicked($quote, $all, $request->user());
        } else {
            $d = $request->validate(['picked' => ['array'], 'picked.*' => ['nullable', 'integer', 'min:0', 'max:100000']]);
            SalesPicking::setPicked($quote, $d['picked'] ?? [], $request->user());
        }

        return $this->back($quote, __('psales.picking.saved'));
    }

    public function scan(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->guard($request);
        $code = $request->validate(['code' => ['required', 'string', 'max:64']])['code'];
        $line = SalesPicking::scan($quote, $code, $request->user());

        return $this->back($quote, __('psales.picking.scanned', ['name' => $line->name, 'n' => $line->picked_qty, 'of' => SalesPicking::need($line)]), 'scan');
    }

    public function addPackage(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->guard($request);
        $d = $request->validate(['kind' => ['required', Rule::in(SalesPackage::KINDS)], 'weight' => ['nullable', 'numeric', 'min:0', 'max:5000'], 'note' => ['nullable', 'string', 'max:120']]);
        $p = SalesPicking::addPackage($quote, $d['kind'], isset($d['weight']) ? (float) $d['weight'] : null, $d['note'] ?? null);

        return $this->back($quote, __('psales.picking.package_added', ['n' => $p->number]), 'packages');
    }

    public function pack(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->guard($request);
        $d = $request->validate(['contents' => ['array'], 'meta' => ['array']]);
        SalesPicking::pack($quote->load('packages'), $d['contents'] ?? [], $d['meta'] ?? []);

        return $this->back($quote, __('psales.picking.packed'), 'packages');
    }

    public function removePackage(Request $request, SalesQuote $quote, SalesPackage $package): RedirectResponse
    {
        $this->guard($request);
        abort_unless($package->sales_quote_id === $quote->id, 404);
        SalesPicking::removePackage($quote, $package);

        return $this->back($quote, __('psales.picking.package_removed'), 'packages');
    }

    public function finish(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->guard($request);
        $d = $request->validate([
            'handover' => ['required', Rule::in(['pickup', 'delivery'])],
            'address' => ['nullable', 'required_if:handover,delivery', 'string', 'max:500'],
        ], ['handover.required' => __('psales.goods.errors.handover'), 'address.required_if' => __('psales.picking.errors.address')]);
        SalesPicking::finish($quote, $d['handover'], $d['address'] ?? null, $request->user());

        return redirect()->route('warehouse.salespick.show', $quote)->with('status', __('psales.goods.prepared_done'));
    }

    /** Picking list, delivery note or package labels. */
    public function doc(Request $request, SalesQuote $quote, string $type): View
    {
        return self::render($quote, $type);
    }

    public static function render(SalesQuote $quote, string $type): View
    {
        abort_unless(in_array($quote->status, ['accepted', 'confirmed', 'delivered'], true), 404);
        $quote->load(['lines.item', 'company.addresses', 'contact', 'owner', 'packages.contents.line.item']);
        if ($type !== 'pick') {
            app()->setLocale(array_key_exists($quote->language, config('cluk.locales')) ? $quote->language : 'en');
        }
        $view = ['pick' => 'psales.pick-doc', 'dn' => 'psales.dn-doc', 'lbl' => 'psales.labels'][$type];

        return view($view, ['q' => $quote, 'type' => $type, 'lines' => SalesPicking::lines($quote), 'me' => CompanyDetail::current(),
            'address' => SalesPicking::address($quote), 'code' => $quote->docCode(['pick' => 'S-PICK', 'dn' => 'S-DN', 'lbl' => 'S-DN'][$type])]);
    }

    private function canWork(Request $request): bool
    {
        return $request->user()->canUseModule('warehouse', 2) || $request->user()->canUseModule('sales', 2);
    }

    private function guard(Request $request): void
    {
        abort_unless($this->canWork($request), 403);
    }

    private function back(SalesQuote $quote, string $msg, string $anchor = 'pick'): RedirectResponse
    {
        return redirect()->to(route('warehouse.salespick.show', $quote).'#'.$anchor)->with('status', $msg);
    }
}
