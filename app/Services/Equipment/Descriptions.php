<?php

namespace App\Services\Equipment;

use App\Models\AuditLog;
use App\Models\Equipment\Item;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the description of every active dry-hire item (not the Afrit 6 services) in English, Dutch (Flanders),
 * French (Belgium) and Spanish with Claude (ANTHROPIC_API_KEY): one to three short sentences from the brand, type,
 * name, category, contents and the old description, without inventing figures. A few items per run, in the
 * background, website items first. The old text stays in descriptions_old; each item is done once.
 */
class Descriptions
{
    public const URL = 'https://api.anthropic.com/v1/messages';

    public const BATCH = 8;

    public static function pending()
    {
        return Item::where('active', true)->where('kind', '!=', 'service')->whereNull('descriptions_written_at');
    }

    /** @return array{done: int, left: int} */
    public static function progress(): array
    {
        return ['done' => Item::whereNotNull('descriptions_written_at')->count(), 'left' => self::pending()->count()];
    }

    /** One batch. Returns how many items got their new descriptions. */
    public static function run(int $batch = self::BATCH): int
    {
        if (! filled(config('services.anthropic.key')) || Cache::get('descriptions.pause') || ! Cache::add('descriptions.lock', 1, 300)) {
            return 0;
        }
        try {
            $skip = Cache::get('descriptions.skip', []);
            $items = self::pending()->whereNotIn('id', array_keys(array_filter($skip, fn ($n) => $n >= 3)))->with(['productCategory', 'productSubcategory', 'contents'])
                ->orderByDesc('on_website')->orderBy('id')->limit($batch)->get();
            if ($items->isEmpty()) {
                return 0;
            }
            $out = self::write($items);
            if ($out === null) {
                Cache::put('descriptions.pause', true, 300); // the service did not answer well: try again in 5 minutes

                return 0;
            }
            $n = 0;
            foreach ($items as $i) {
                $d = $out[(string) $i->id] ?? null;
                $new = is_array($d) ? array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : '', array_intersect_key($d, array_flip(['en', 'nl', 'fr', 'es'])))) : [];
                if (count($new) !== 4) {
                    $skip[$i->id] = ($skip[$i->id] ?? 0) + 1; // not complete: tried again later, at most 3 times a day

                    continue;
                }
                $i->forceFill(['descriptions_old' => $i->descriptions_old ?? $i->descriptions, 'descriptions' => $new, 'descriptions_written_at' => now()])->save();
                $n++;
            }
            Cache::put('descriptions.skip', $skip, 86400);
            if ($n && self::pending()->doesntExist()) {
                AuditLog::record('equipment.descriptions_written', null, self::progress());
            }

            return $n;
        } finally {
            Cache::forget('descriptions.lock');
        }
    }

    /** @return array<string, array<string, string>>|null id => [en, nl, fr, es] */
    private static function write($items): ?array
    {
        $data = $items->map(fn (Item $i) => array_filter([
            'id' => $i->id, 'kind' => $i->kind, 'brand' => $i->brand, 'type' => $i->type, 'name' => $i->name,
            'category' => $i->productCategory?->label('en'), 'subcategory' => $i->productSubcategory?->label('en'),
            'weight_kg' => $i->weight_kg ? (float) $i->weight_kg : null,
            'contents' => $i->kind === 'package' && $i->contents->isNotEmpty() ? $i->contents->map(fn ($c) => $c->pivot->qty.' x '.$c->name)->implode('; ') : null,
            'old_description' => $i->descriptions ? implode(' / ', array_filter($i->descriptions)) : null,
        ], fn ($v) => $v !== null && $v !== ''))->values()->all();
        $prompt = "You write the product descriptions of CLUK's dry-hire catalogue. CLUK rents event equipment in Belgium (sound, light, video, rigging, power, staging, cables) to technicians and event organisers, who know the gear.\n"
            ."For each item below write one to three short sentences (at most 300 characters) that tell a technician what it is: the kind of product and its main, verifiable characteristics.\n"
            ."Rules:\n"
            ."- Use the data (brand, type, name, category, contents, old description) and what you know for certain about that exact model from the manufacturer (e.g. 'supercardioid condenser vocal microphone', 'dual 21-inch subwoofer', '16-fader digital mixing console'). If you are not sure of a fact, leave it out.\n"
            ."- Never invent or guess figures, specifications, quantities, compatibility or features. Keep the figures given in the data (lengths, counts, connectors, sizes) exactly.\n"
            ."- No claims about how or where it is usually used (no 'often used as front fill', 'ideal for festivals', 'perfect for…'), no marketing words, no prices, no availability, do not mention CLUK.\n"
            ."- Do not repeat the brand or model name twice, do not mention the catalogue category as such ('listed under…'), and no filler like 'a microphone for capturing sound'. If you know nothing beyond the name, one plain sentence is enough.\n"
            ."- Keep brand, model and connector names (Harting, Socapex, powerCON, XLR, DMX, CEE…) as they are.\n"
            ."Then translate each description into Dutch as written in Flanders, French as written in Belgium and Spanish (Spain), with the same content.\n"
            ."Answer with JSON only, in this shape: {\"<id>\": {\"en\": \"...\", \"nl\": \"...\", \"fr\": \"...\", \"es\": \"...\"}, ...}\n\n"
            .json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        try {
            $res = Http::timeout(120)->withHeaders(['x-api-key' => (string) config('services.anthropic.key'), 'anthropic-version' => '2023-06-01'])
                ->post(self::URL, ['model' => config('services.anthropic.descriptions_model') ?: config('services.anthropic.model'), 'max_tokens' => 8000, 'messages' => [['role' => 'user', 'content' => $prompt]]]);
            if (! $res->successful()) {
                return self::fail('http '.$res->status().' '.mb_substr((string) $res->json('error.message'), 0, 200));
            }
            $text = (string) collect($res->json('content', []))->where('type', 'text')->pluck('text')->implode('');
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            $json = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

            return is_array($json) ? $json : self::fail('answer not JSON (stop: '.$res->json('stop_reason').', '.strlen($text).' chars)');
        } catch (Throwable $e) {
            return self::fail(mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** Why the last batch failed: kept a day, shown by the server report. */
    private static function fail(string $why): null
    {
        Log::error('Item descriptions failed: '.$why);
        Cache::put('descriptions.error', now()->format('d/m H:i').' '.$why, 86400);

        return null;
    }
}
