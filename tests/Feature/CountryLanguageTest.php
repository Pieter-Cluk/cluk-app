<?php

namespace Tests\Feature;

use App\Support\CountryLanguage;
use Tests\TestCase;

/** The language we write to a customer in, from country and postcode. */
class CountryLanguageTest extends TestCase
{
    public function test_the_rules(): void
    {
        $cases = [
            ['BE', '9870', 'nl'], ['BE', '1000', 'fr'], ['BE', '1210', 'fr'], ['BE', '1300', 'fr'], ['BE', '1500', 'nl'], ['BE', '2000', 'nl'],
            ['BE', '3000', 'nl'], ['BE', '4000', 'fr'], ['BE', '7000', 'fr'], ['BE', '8000', 'nl'], ['BE', 'B-1050', 'fr'], ['BE', '', null],
            ['NL', '1012 AB', 'nl'], ['FR', '75001', 'fr'], ['LU', 'L-1234', 'fr'], ['SN', null, 'fr'], ['re', null, 'fr'],
            ['CH', '1201', 'fr'], ['CH', '8001', 'en'], ['CA', 'H2X 1Y4', 'fr'], ['CA', 'M5V 2T6', 'en'],
            ['ES', '28001', 'es'], ['MX', null, 'es'], ['AR', null, 'es'],
            ['DE', '10115', 'en'], ['GB', 'SW1A 1AA', 'en'], ['UK', null, 'en'], ['US', null, 'en'], [null, null, null], ['', '9870', null],
        ];
        foreach ($cases as [$country, $pc, $lang]) {
            $this->assertSame($lang, CountryLanguage::for($country, $pc), $country.' '.$pc);
        }
    }
}
