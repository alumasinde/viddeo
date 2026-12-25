<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiTasks;
use App\Services\Ai\ContentBuilder;
use App\Services\Ai\Drivers\MockDriver;
use PHPUnit\Framework\TestCase;

final class AiTasksTest extends TestCase
{
    public function testDecodeToleratesFencesAndPreamble(): void
    {
        $this->assertSame(['a' => 1], AiTasks::decode("Sure!\n```json\n{\"a\":1}\n```"));
        $this->expectException(AiProviderException::class);
        AiTasks::decode('no json here');
    }

    public function testNormalizeClampsAndStripsUntrustedOutput(): void
    {
        $out = AiTasks::normalize('storyboard', ['title' => '<b>Promo</b>', 'scenes' => [
            ['title' => 'Hook', 'duration_s' => 999, 'transition' => 'slide', 'on_screen_text' => '<script>x</script>Hi'],
            'junk',
            ['duration_s' => 'abc'],
        ]]);
        $this->assertSame('Promo', $out['title']);
        $this->assertCount(2, $out['scenes']);
        $this->assertSame(20.0, $out['scenes'][0]['duration_s']);
        $this->assertSame('xHi', $out['scenes'][0]['on_screen_text']);
        $this->assertSame('Scene 3', $out['scenes'][1]['title']);
        $this->assertSame(4.0, $out['scenes'][1]['duration_s']);
    }

    public function testNormalizeRejectsEmptyPrimaryContent(): void
    {
        $this->expectException(AiProviderException::class);
        AiTasks::normalize('headline', ['headlines' => []]);
    }

    public function testColoursKeepOnlyValidHex(): void
    {
        $out = AiTasks::normalize('colors', ['palettes' => [['name' => 'A', 'colors' => ['#ABCDEF', 'red', '123456', '#12']], ['name' => 'B', 'colors' => ['#000000']]]]);
        $this->assertCount(1, $out['palettes']);
        $this->assertSame(['#abcdef', '#123456'], $out['palettes'][0]['colors']);
    }

    public function testMockDriverProducesValidOutputForEveryTask(): void
    {
        $driver = new MockDriver();
        foreach (array_keys(AiTasks::TASKS) as $task) {
            $res = $driver->text('sys', 'prompt', ['task' => $task, 'brief' => 'Create an advertisement for a Nairobi car hire company promoting a Nissan X-Trail']);
            $out = AiTasks::normalize($task, AiTasks::decode($res['content']));
            $this->assertNotEmpty($out, $task);
        }
    }

    public function testMockSubjectExtraction(): void
    {
        [$product, $business] = MockDriver::subject('Create an advertisement for a Nairobi car hire company promoting a Nissan X-Trail');
        $this->assertSame('Nissan X-Trail', $product);
        $this->assertSame('Nairobi car hire company', $business);
    }

    public function testCuesFromTextSplitsAndFitsSpan(): void
    {
        $cues = ContentBuilder::cuesFromText('Looking for a reliable SUV for the weekend in Nairobi? Book with us today and drive away happy.', 2.0, 6.0);
        $this->assertGreaterThan(1, count($cues));
        foreach ($cues as $c) {
            $this->assertLessThanOrEqual(42, mb_strlen($c['text']));
        }
        $this->assertSame(2.0, $cues[0]['start_s']);
        $this->assertEqualsWithDelta(8.0, end($cues)['end_s'], 0.01);
    }

    public function testStoryboardBecomesEditableVideoDocument(): void
    {
        $doc = (new ContentBuilder())->videoFromScenes([
            ['title' => 'Hook', 'on_screen_text' => 'Weekend SUV deals', 'voiceover' => 'Need an SUV this weekend?', 'duration_s' => 3, 'transition' => 'fade'],
            ['title' => 'CTA', 'on_screen_text' => 'Book now', 'voiceover' => 'Book today.', 'duration_s' => 2, 'transition' => 'push left'],
        ], 1080, 1920, ['#ffffff', '#111111']);
        $this->assertSame('video', $doc['type']);
        $this->assertSame(5000, $doc['duration_ms']);
        $colors = array_values(array_filter($doc['clips'], fn ($c) => $c['kind'] === 'color'));
        $this->assertCount(2, $colors);
        $this->assertSame('slideleft', $colors[1]['transition_in']['type']);
        $titles = array_values(array_filter($doc['clips'], fn ($c) => $c['kind'] === 'text' && empty($c['text']['subtitle'])));
        $this->assertSame('#111111', $titles[0]['text']['color'], 'dark text on a light scene');
        $this->assertNotEmpty(array_filter($doc['clips'], fn ($c) => !empty($c['text']['subtitle'])));
    }

    public function testCopyBecomesDesignDocument(): void
    {
        $doc = (new ContentBuilder())->designFromCopy(['headline' => 'Weekend deals', 'body' => 'Great SUVs.', 'cta' => 'Book now'], 1080, 1080, [], 'Inter', 'Inter', '');
        $texts = array_map(fn ($e) => $e['text']['content'], array_filter($doc['pages'][0]['elements'], fn ($e) => $e['type'] === 'text'));
        $this->assertSame(['Weekend deals', 'Great SUVs.', 'Book now'], array_values($texts));
    }
}
