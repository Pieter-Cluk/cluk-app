<?php

use App\Models\AuditLog;
use App\Support\CountryLanguage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The language of companies and their contacts set by country (Pieter, 17/12/2026): Dutch for the Netherlands and
 * Flanders, French for Wallonia, Brussels and French-speaking countries, Spanish for Spanish-speaking countries,
 * English for the rest (rules in CountryLanguage). Companies without a country, or Belgian ones without a postcode,
 * keep their language. A contact gets the language of its (first) company; contacts without a company keep theirs.
 * One audit entry with what changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $companies = $contacts = [];
        $lang = []; // company id => language (new or kept)
        DB::table('companies')->orderBy('id')->select(['id', 'country', 'postcode', 'language'])->chunk(500, function ($rows) use (&$companies, &$lang) {
            foreach ($rows as $r) {
                $new = CountryLanguage::for($r->country, $r->postcode);
                $lang[$r->id] = $new ?? $r->language;
                if ($new !== null && $new !== $r->language) {
                    DB::table('companies')->where('id', $r->id)->update(['language' => $new]);
                    $companies[($r->language ?? '-').'>'.$new][] = $r->id;
                }
            }
        });
        $first = DB::table('company_contact')->selectRaw('contact_id, min(company_id) as company_id')->groupBy('contact_id')->pluck('company_id', 'contact_id');
        DB::table('contacts')->orderBy('id')->select(['id', 'language'])->chunk(1000, function ($rows) use (&$contacts, $first, $lang) {
            foreach ($rows as $r) {
                $new = isset($first[$r->id]) ? ($lang[$first[$r->id]] ?? null) : null;
                if ($new !== null && $new !== $r->language) {
                    DB::table('contacts')->where('id', $r->id)->update(['language' => $new]);
                    $contacts[($r->language ?? '-').'>'.$new] = ($contacts[($r->language ?? '-').'>'.$new] ?? 0) + 1;
                }
            }
        });
        if ($companies || $contacts) {
            AuditLog::record('companies.languages_corrected', null, [
                'companies' => array_map('count', $companies),
                'contacts' => $contacts,
                'company_ids' => array_map(fn ($ids) => implode(',', $ids), $companies),
                'rule' => 'NL and Flanders: nl; Wallonia, Brussels and French-speaking countries: fr; Spanish-speaking countries: es; the rest: en',
            ]);
        }
    }

    public function down(): void
    {
        // The old languages are in the audit log (company_ids per change).
    }
};
