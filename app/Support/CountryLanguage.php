<?php

namespace App\Support;

/**
 * The language we write to a customer in, from the country and postcode (Pieter, 17/12/2026):
 * Dutch for the Netherlands and Flanders; French for Wallonia, the Brussels region and countries with French as a
 * native (official) language; Spanish for countries with Spanish as a native language; English for the rest.
 * Belgium and Switzerland go by postcode, Canada by the first letter of the postal code (Québec: G, H, J).
 */
class CountryLanguage
{
    /** French is an official language (and the overseas territories of France). */
    public const FRENCH = ['FR', 'MC', 'LU', 'BJ', 'BF', 'BI', 'CM', 'CF', 'TD', 'KM', 'CG', 'CD', 'CI', 'DJ', 'GA', 'GN', 'HT', 'MG', 'ML', 'NE', 'RW', 'SN', 'SC', 'TG', 'VU',
        'GF', 'GP', 'MQ', 'RE', 'YT', 'PF', 'NC', 'PM', 'WF', 'TF', 'BL', 'MF'];

    /** Spanish is the native language. */
    public const SPANISH = ['ES', 'MX', 'GT', 'HN', 'SV', 'NI', 'CR', 'PA', 'CU', 'DO', 'PR', 'CO', 'VE', 'EC', 'PE', 'BO', 'PY', 'CL', 'AR', 'UY', 'GQ'];

    /** en, nl, fr or es; null when it cannot be told (no country, or a Belgian address without postcode). */
    public static function for(?string $country, ?string $postcode = null): ?string
    {
        $c = strtoupper(trim((string) $country));
        $c = $c === 'UK' ? 'GB' : $c;
        if (! preg_match('/^[A-Z]{2}$/', $c)) {
            return null;
        }
        $pc = strtoupper(preg_replace('/\s+/', '', (string) $postcode));
        $num = preg_match('/(\d{4})/', $pc, $m) ? (int) $m[1] : null;
        if ($c === 'BE') {
            if ($num === null) {
                return null;
            }

            // 1000–1299 Brussels region, 1300–1499 Walloon Brabant, 4000–7999 Wallonia: French. 1500–3999, 8000–9999 Flanders: Dutch.
            return ($num < 1500 || ($num >= 4000 && $num < 8000)) ? 'fr' : 'nl';
        }
        if ($c === 'NL') {
            return 'nl';
        }
        if ($c === 'CH') {
            return $num !== null && $num >= 1000 && $num < 3000 ? 'fr' : 'en'; // Romandie
        }
        if ($c === 'CA') {
            return in_array(substr($pc, 0, 1), ['G', 'H', 'J'], true) ? 'fr' : 'en'; // Québec
        }
        if (in_array($c, self::FRENCH, true)) {
            return 'fr';
        }

        return in_array($c, self::SPANISH, true) ? 'es' : 'en';
    }
}
