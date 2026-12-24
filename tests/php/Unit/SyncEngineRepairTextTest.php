<?php
/**
 * Primary-wins repair compares text, not the markup a store adds on read
 */

class SyncEngineRepairTextTest extends WC_Multi_Store_TestCase
{
    private function normalize(mixed $value): string
    {
        $method = new ReflectionMethod(WC_Multi_Store_Sync_Engine::class, 'normalize_repair_text');
        return $method->invoke(null, $value);
    }

    public function test_wpautop_output_matches_raw_description(): void
    {
        $raw = "First line\nsecond line\r\n\r\nNew paragraph with <strong>bold</strong>";
        $view = "<p>First line<br />\nsecond line</p>\n<p>New paragraph with <strong>bold</strong></p>\n";

        $this->assertSame($this->normalize($raw), $this->normalize($view));
    }

    public function test_kses_entities_match_raw_text(): void
    {
        $this->assertSame($this->normalize('Tom & Jerry "set"'), $this->normalize('Tom &amp; Jerry &quot;set&quot;'));
        $this->assertSame($this->normalize("a\u{00A0}b"), $this->normalize('a&nbsp;b'));
    }

    public function test_real_content_change_still_differs(): void
    {
        $this->assertNotSame($this->normalize('<p>Old text</p>'), $this->normalize('New text'));
        $this->assertNotSame($this->normalize('<strong>x</strong>'), $this->normalize('x'));
    }

    public function test_non_scalar_is_empty(): void
    {
        $this->assertSame('', $this->normalize(null));
        $this->assertSame('', $this->normalize(['x']));
    }
}
