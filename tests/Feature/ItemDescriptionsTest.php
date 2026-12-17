<?php

namespace Tests\Feature;

use App\Models\Equipment\Item;
use App\Services\Equipment\Descriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Dry-hire descriptions written in four languages, a batch at a time; the old text is kept. */
class ItemDescriptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_descriptions_are_written_once_in_four_languages(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $k2 = Item::create(['number' => 'K2', 'kind' => 'item', 'brand' => 'L-Acoustics', 'type' => 'K2', 'name' => 'L-Acoustics K2', 'serial' => true, 'active' => true, 'descriptions' => ['en' => 'Line array']]);
        $kit = Item::create(['number' => 'KIT', 'kind' => 'item', 'name' => 'Harting kit 2,5# - 10x 20 m', 'serial' => false, 'stock_qty' => 1, 'active' => true]);
        $desk = Item::create(['number' => 'TEST-SERVICE', 'kind' => 'service', 'name' => 'Desk test', 'serial' => false, 'active' => true, 'descriptions' => ['en' => 'Free desk']]);
        $text = fn ($w) => ['en' => "$w EN", 'nl' => "$w NL", 'fr' => "$w FR", 'es' => "$w ES"];
        Http::fake([Descriptions::URL => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
            (string) $k2->id => $text('K2'),
            (string) $kit->id => ['en' => 'only English'], // incomplete: tried again later
        ])]]])]);

        $this->assertSame(1, Descriptions::run());
        $k2->refresh();
        $this->assertSame($text('K2'), $k2->descriptions);
        $this->assertSame(['en' => 'Line array'], $k2->descriptions_old);
        $this->assertSame('K2 FR', $k2->description('fr'));
        $this->assertNull($kit->fresh()->descriptions_written_at);
        $this->assertSame(['en' => 'Free desk'], $desk->fresh()->descriptions, 'Afrit 6 services are not touched');
        $this->assertSame(1, Descriptions::progress()['done']);
        $this->assertTrue(Descriptions::pending()->whereKey($kit->id)->exists());
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['content'], 'Harting kit 2,5# - 10x 20 m') && ! str_contains($r['messages'][0]['content'], 'Desk test'));
    }

    public function test_nothing_happens_without_the_key(): void
    {
        config(['services.anthropic.key' => null]);
        Http::fake();
        Item::create(['number' => 'K2', 'kind' => 'item', 'name' => 'K2', 'serial' => true, 'active' => true]);
        $this->assertSame(0, Descriptions::run());
        Http::assertNothingSent();
    }
}
