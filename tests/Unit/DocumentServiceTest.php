<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Exceptions\ValidationException;
use App\Services\Editor\DocumentService;
use PHPUnit\Framework\TestCase;

final class DocumentServiceTest extends TestCase
{
    private DocumentService $docs;

    protected function setUp(): void
    {
        $this->docs = new DocumentService();
    }

    private function video(): array
    {
        return $this->docs->blank('video', 1920, 1080, 30);
    }

    public function testBlankVideoHasDefaultTracks(): void
    {
        $doc = $this->video();
        $this->assertSame('video', $doc['type']);
        $this->assertSame(['text', 'video', 'audio'], array_column($doc['tracks'], 'kind'));
        $this->assertSame([], $doc['clips']);
    }

    public function testSanitizeKeepsValidTextClip(): void
    {
        $doc = $this->video();
        $doc['clips'][] = ['id' => 'clp_test1', 'track_id' => $doc['tracks'][0]['id'], 'kind' => 'text', 'start_ms' => 500, 'duration_ms' => 2000, 'text' => ['content' => '<b>Hi</b>', 'color' => '#ffffff']];
        $out = $this->docs->sanitize($doc, 'video')['document'];
        $this->assertCount(1, $out['clips']);
        $this->assertSame(500, $out['clips'][0]['start_ms']);
        $this->assertSame(2500, $out['duration_ms']);
    }

    public function testDropsClipOnUnknownTrack(): void
    {
        $doc = $this->video();
        $doc['clips'][] = ['id' => 'clp_x', 'track_id' => 'trk_nope', 'kind' => 'text', 'start_ms' => 0, 'duration_ms' => 1000];
        $this->assertSame([], $this->docs->sanitize($doc, 'video')['document']['clips']);
    }

    public function testCollectsReferencedAssets(): void
    {
        $doc = $this->video();
        $uuid = '01a2a803-607a-74d5-af76-b4096e2f99f5';
        $doc['clips'][] = ['id' => 'clp_v', 'track_id' => $doc['tracks'][1]['id'], 'kind' => 'video', 'asset' => $uuid, 'start_ms' => 0, 'duration_ms' => 1000];
        $this->assertSame([$uuid], $this->docs->sanitize($doc, 'video')['asset_ids']);
    }

    public function testRejectsInvalidTrackKind(): void
    {
        $doc = $this->video();
        $doc['tracks'][0]['kind'] = 'shell';
        $this->expectException(ValidationException::class);
        $this->docs->sanitize($doc, 'video');
    }

    public function testRejectsWrongDocumentType(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->sanitize($this->video(), 'design');
    }

    public function testRejectsUnknownSchema(): void
    {
        $doc = $this->video();
        $doc['schema'] = 'other';
        $this->expectException(ValidationException::class);
        $this->docs->sanitize($doc, 'video');
    }

    public function testRejectsNonUuidMedia(): void
    {
        $doc = $this->video();
        $doc['clips'][] = ['id' => 'clp_v', 'track_id' => $doc['tracks'][1]['id'], 'kind' => 'video', 'asset' => '../../etc/passwd', 'start_ms' => 0, 'duration_ms' => 1000];
        $this->expectException(ValidationException::class);
        $this->docs->sanitize($doc, 'video');
    }

    public function testDesignRoundTrip(): void
    {
        $doc = $this->docs->blank('design', 1080, 1080);
        $out = $this->docs->sanitize($doc, 'design')['document'];
        $this->assertSame('design', $out['type']);
        $this->assertNotEmpty($out['pages']);
    }
}
