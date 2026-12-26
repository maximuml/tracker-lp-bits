<?php

namespace Tests\Integration\Support;

use App\Support\Strings;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
class StringsRenderTest extends TestCase
{
    public function test_hidden_wraps_in_span(): void
    {
        $this->assertSame('<span class="hidden-text">1.2.3.4</span>', rtrim((string) Strings::hidden('1.2.3.4')));
        $this->assertSame('<span class="hidden-text"></span>', rtrim((string) Strings::hidden('')));
    }

    public function test_hidden_does_not_escape_input(): void
    {
        // Pinned legacy contract: hide_text() does not escape — every
        // existing call site already passes pre-escaped or
        // application-controlled text. A "safe" refactor that
        // wraps the input in htmlspecialchars() would double-escape
        // every existing call site.
        $this->assertSame(
            '<span class="hidden-text"><b>raw</b></span>',
            rtrim((string) Strings::hidden('<b>raw</b>')),
        );
    }

    public function test_highlight_wraps_single_match(): void
    {
        $this->assertSame(
            'before <b><span class="striking">match</span></b> after',
            (string) Strings::highlight('match', 'before match after'),
        );
    }

    public function test_highlight_is_case_insensitive_but_preserves_matched_case(): void
    {
        $this->assertSame(
            'a <b><span class="striking">Foo</span></b> b <b><span class="striking">FOO</span></b> c',
            (string) Strings::highlight('foo', 'a Foo b FOO c'),
        );
    }

    public function test_highlight_empty_needle_returns_subject_unchanged(): void
    {
        $this->assertSame('unchanged', (string) Strings::highlight('', 'unchanged'));
    }

    public function test_highlight_no_match_returns_subject_unchanged(): void
    {
        $this->assertSame('nothing here', (string) Strings::highlight('xyz', 'nothing here'));
    }

    public function test_highlight_wraps_repeated_matches_once(): void
    {
        // Audit5 N08 superseded the legacy "double-wrap" quirk this test
        // used to pin: the re-wrapping was the exponential-growth DoS
        // vector itself, not a rendering contract worth keeping. Matches
        // are now wrapped exactly once in a single pass.
        $this->assertSame(
            'a<b><span class="striking">x</span></b>b<b><span class="striking">x</span></b>c',
            (string) Strings::highlight('x', 'axbxc'),
        );
    }

    public function test_highlight_does_not_treat_needle_as_regex(): void
    {
        // Legacy contract: needle is a literal substring. A regex
        // metacharacter survives intact.
        $this->assertSame(
            'before <b><span class="striking">a.b</span></b> after',
            (string) Strings::highlight('a.b', 'before a.b after'),
        );
    }

    public function test_highlight_never_marks_inside_an_entity(): void
    {
        $this->assertSame('R&amp;D &#039;x&#039;', (string) Strings::highlight('amp', 'R&amp;D &#039;x&#039;'));
        $this->assertSame('R&amp;D &#039;x&#039;', (string) Strings::highlight('39', 'R&amp;D &#039;x&#039;'));
    }

    public function test_highlight_matches_escaped_special_characters(): void
    {
        $this->assertSame('[R&amp;D]', (string) Strings::highlight('R&D', 'R&amp;D', '[', ']'));
        $this->assertSame('[R&amp;D]', (string) Strings::highlight('R&amp;D', 'R&amp;D', '[', ']'));
        $this->assertSame('[it&#039;s] a/b', (string) Strings::highlight("it's", 'it&#039;s a/b', '[', ']'));
        $this->assertSame('it&#039;s [a/b]', (string) Strings::highlight('a/b', 'it&#039;s a/b', '[', ']'));
    }
}
