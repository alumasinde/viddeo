<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Templates\BrandKitService;
use PHPUnit\Framework\TestCase;

final class BrandKitApplyTest extends TestCase
{
    private function service(): BrandKitService
    {
        return (new \ReflectionClass(BrandKitService::class))->newInstanceWithoutConstructor();
    }

    private function kit(array $over = []): array
    {
        return $over + [
            'uuid' => '01a2a807-a44f-7758-94db-4506cd108625', 'name' => 'Kit', 'business_name' => 'Nairobi Drive', 'tagline' => 'SUVs',
            'website' => 'https://nd.example', 'is_default' => 1, 'guidelines' => null, 'logo_asset_id' => null,
            'colors' => json_encode(['primary' => ['#6d28d9'], 'secondary' => ['#22c55e']]),
            'fonts' => json_encode(['heading' => ['family' => 'Montserrat', 'weight' => 700], 'body' => ['family' => 'Lato', 'weight' => 400]]),
            'contact' => json_encode(['phone' => '+254 700 000 000', 'email' => 'a@nd.example']),
            'social_accounts' => json_encode([]), 'created_at' => null, 'updated_at' => null,
        ];
    }

    private function doc(): array
    {
        $text = fn ($c, $w, $fill) => ['type' => 'text', 'fill' => $fill, 'text' => ['content' => $c, 'fontFamily' => 'Inter', 'fontWeight' => $w]];
        return ['type' => 'design', 'fonts' => ['Inter'], 'pages' => [['elements' => [
            $text('{{brand.name}}', 700, '#f59e0b'),
            $text('Call {{brand.phone}} · {{brand.website}}', 400, '#f59e0b'),
            ['type' => 'shape', 'fill' => '#f59e0b'],
            ['type' => 'shape', 'fill' => '#0f172a', 'stroke' => ['color' => '#0f172a', 'width' => 2]],
        ]]]];
    }

    public function testReplacesBrandTokens(): void
    {
        $out = $this->service()->apply($this->doc(), $this->kit());
        $els = $out['pages'][0]['elements'];
        $this->assertSame('Nairobi Drive', $els[0]['text']['content']);
        $this->assertSame('Call +254 700 000 000 · https://nd.example', $els[1]['text']['content']);
    }

    public function testHeadingAndBodyFontsByWeight(): void
    {
        $out = $this->service()->apply($this->doc(), $this->kit());
        $this->assertSame('Montserrat', $out['pages'][0]['elements'][0]['text']['fontFamily']);
        $this->assertSame('Lato', $out['pages'][0]['elements'][1]['text']['fontFamily']);
        $this->assertContains('Montserrat', $out['fonts']);
        $this->assertContains('Lato', $out['fonts']);
    }

    public function testDominantColoursMapOntoPaletteInOrder(): void
    {
        $out = $this->service()->apply($this->doc(), $this->kit());
        $els = $out['pages'][0]['elements'];
        $this->assertSame('#6d28d9', $els[0]['fill']);
        $this->assertSame('#6d28d9', $els[2]['fill']);
        $this->assertSame('#22c55e', $els[3]['fill']);
        $this->assertSame('#22c55e', $els[3]['stroke']['color']);
    }

    public function testEmptyPaletteLeavesColoursAndMissingFieldsBlank(): void
    {
        $kit = $this->kit(['colors' => json_encode(['primary' => [], 'secondary' => []]), 'website' => null]);
        $out = $this->service()->apply($this->doc(), $kit);
        $this->assertSame('#f59e0b', $out['pages'][0]['elements'][0]['fill']);
        $this->assertSame('Call +254 700 000 000 · ', $out['pages'][0]['elements'][1]['text']['content']);
    }

    public function testBusinessNameFallsBackToKitName(): void
    {
        $out = $this->service()->apply($this->doc(), $this->kit(['business_name' => null]));
        $this->assertSame('Kit', $out['pages'][0]['elements'][0]['text']['content']);
    }
}
