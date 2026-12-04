<?php

declare(strict_types=1);

namespace App\Support\Html;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * SafeHtml value object.
 *
 * Wraps an HTML string that has been sanitized and is safe to render
 * in a Blade template via `{!! !!}`. The string cannot be accessed
 * accidentally as a plain string — callers must explicitly call
 * `toHtml()` or use the `BladeSafeHtml` Blade directive.
 *
 * This creates a type boundary between "untrusted string" and
 * "HTML that has been sanitized", preventing accidental raw output
 * of user-controlled data.
 */
final class SafeHtml extends HtmlString
{
    private function __construct(string $html)
    {
        parent::__construct($html);
    }

    /**
     * Create a SafeHtml instance from already-sanitized HTML.
     *
     * Use this when the HTML has been produced by a trusted source
     * (e.g. BBCode renderer, framework-generated markup, or a
     * hardcoded template). Idempotent: a SafeHtml input is returned
     * unchanged, so mixed string|SafeHtml view-data can be wrapped
     * at the boundary without instanceof checks.
     */
    public static function fromTrustedHtml(string|self $html): self
    {
        return $html instanceof self ? $html : new self($html);
    }

    /**
     * Create a SafeHtml instance from a Blade view render.
     *
     * The view is rendered with escaped `{{ }}` props, so the
     * resulting markup is trusted by construction. Equivalent to
     * `fromTrustedHtml(trim(view($view, $data)->render()))`.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    public static function fromView(string $view, array $data = []): self
    {
        return new self(trim(view($view, $data)->render()));
    }

    /**
     * Create a SafeHtml instance by sanitizing untrusted HTML.
     *
     * Uses the HtmlSanitizer to strip dangerous tags, attributes,
     * and URL schemes while preserving safe formatting.
     */
    public static function fromUntrustedHtml(string $html): self
    {
        return new self(HtmlSanitizer::sanitize($html));
    }

    /**
     * Create a SafeHtml instance from plain text (not HTML).
     *
     * The text is escaped via htmlspecialchars so it is safe to
     * render in an HTML context.
     */
    /**
     * Provenance-typed wrapper for HTML produced by the bbcode/comment
     * rendering pipeline (Comment::format, Format::formatComment). The
     * pipeline escapes raw input HTML before generating markup, so its
     * output is trusted by construction. Prefer this over bare
     * fromTrustedHtml() — it documents WHY the string is safe.
     */
    public static function fromRenderedContent(string|self $html): self
    {
        return $html instanceof self ? $html : new self($html);
    }

    /**
     * Provenance-typed wrapper for staff-authored HTML (news bodies, FAQ
     * answers, rules). Trusted because the author is trusted — not because
     * the content is sanitized. Prefer this over bare fromTrustedHtml() so
     * the trust derivation is visible at the call site.
     */
    public static function fromStaffHtml(string|self $html): self
    {
        return $html instanceof self ? $html : new self($html);
    }

    public static function fromPlainText(string $text): self
    {
        return new self(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * Concatenate with another SafeHtml instance.
     */
    public function append(Htmlable $other): self
    {
        return new self($this->toHtml().$other->toHtml());
    }
}
