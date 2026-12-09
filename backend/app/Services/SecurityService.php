<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

class SecurityService
{
    public const GA_TRACKING_ID_REGEX = '/^(G-[A-Z0-9]{4,20}|UA-\d{4,10}-\d{1,4})$/';

    /**
     * Allowed HTML tags for rich content (TipTap / WYSIWYG editor).
     */
    protected static array $allowedTags = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'b', 'strong', 'i', 'em', 'u', 's', 'del', 'strike',
        'ul', 'ol', 'li', 'blockquote', 'hr', 'br',
        'a', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
        'code', 'pre', 'span', 'div', 'sub', 'sup', 'figure', 'figcaption',
    ];

    /**
     * Tags whose entire subtree (including inner text/markup) must be stripped.
     */
    protected static array $dropSubtreeTags = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'textarea', 'select', 'option',
        'svg', 'math', 'canvas', 'base', 'meta', 'link', 'template', 'noscript',
    ];

    /**
     * Strict per-tag attribute allowlist (no `on*`, no `style`, no `srcdoc`, no `formaction`).
     */
    protected static array $allowedAttributes = [
        '*'   => ['class', 'title', 'dir', 'lang'],
        'a'   => ['href', 'target', 'rel'],
        'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'td'  => ['colspan', 'rowspan'],
        'th'  => ['colspan', 'rowspan'],
    ];

    /**
     * Sanitize rich HTML content using a DOM allowlist walker to prevent Stored XSS.
     */
    public static function sanitizeHtml(?string $html): string
    {
        if (empty($html)) {
            return '';
        }

        $previousUseErrors = libxml_use_internal_errors(true);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<?xml encoding="utf-8" ?><div id="__sec_root__">' . $html . '</div>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);

        $root = $dom->getElementById('__sec_root__');
        if ($root instanceof DOMElement) {
            self::sanitizeNodeChildren($root, $dom);

            $output = '';
            foreach ($root->childNodes as $child) {
                $output .= $dom->saveHTML($child);
            }
        } else {
            $output = strip_tags($html);
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        return trim($output);
    }

    /**
     * Sanitize plain string input (strip tags and trim).
     */
    public static function sanitizePlainString(?string $string): string
    {
        if (empty($string)) {
            return '';
        }

        return trim(strip_tags($string));
    }

    /**
     * Validate Google Analytics 4 / Universal Analytics Tracking ID format.
     */
    public static function isValidGaTrackingId(?string $trackingId): bool
    {
        if ($trackingId === null || trim($trackingId) === '') {
            return true;
        }

        return (bool) preg_match(self::GA_TRACKING_ID_REGEX, trim($trackingId));
    }

    /**
     * Validate a social URL or handle (allows http/https/mailto URLs or safe handles like `@hmifiti`, rejects dangerous schemes).
     */
    public static function isSafeUrlOrHandle(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return true;
        }

        $trimmed = trim($value);
        if (preg_match('/[\x00-\x1F\x7F<>"]/', $trimmed)) {
            return false;
        }

        $normalized = preg_replace('/\s+/', '', html_entity_decode($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
        if (preg_match('/^(javascript|vbscript|data|file|blob):/i', $normalized)) {
            return false;
        }

        return true;
    }

    private static function sanitizeNodeChildren(DOMNode $parent, DOMDocument $dom): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $node) {
            if ($node->nodeType === XML_COMMENT_NODE || $node->nodeType === XML_PI_NODE) {
                $parent->removeChild($node);
                continue;
            }

            if (!$node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            if (in_array($tag, self::$dropSubtreeTags, true)) {
                $parent->removeChild($node);
                continue;
            }

            // Recursively sanitize children first
            self::sanitizeNodeChildren($node, $dom);

            if (!in_array($tag, self::$allowedTags, true)) {
                // Unwrap disallowed benign tags while keeping their sanitized children
                while ($node->firstChild) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                continue;
            }

            self::sanitizeElementAttributes($node, $tag);
        }
    }

    private static function sanitizeElementAttributes(DOMElement $element, string $tag): void
    {
        $allowedForTag = array_merge(
            self::$allowedAttributes['*'],
            self::$allowedAttributes[$tag] ?? []
        );

        $attrNames = [];
        foreach ($element->attributes as $attr) {
            $attrNames[] = $attr->name;
        }

        foreach ($attrNames as $attrName) {
            $lowerAttr = strtolower($attrName);

            if (!in_array($lowerAttr, $allowedForTag, true)) {
                $element->removeAttribute($attrName);
                continue;
            }

            $value = trim($element->getAttribute($attrName));

            if ($lowerAttr === 'href') {
                if (!self::isSafeHrefUri($value)) {
                    $element->setAttribute('href', '#');
                }
            } elseif ($lowerAttr === 'src') {
                if (!self::isSafeImageSrcUri($value)) {
                    $element->removeAttribute($attrName);
                }
            } elseif ($lowerAttr === 'target') {
                if ($value !== '_blank' && $value !== '_self') {
                    $element->removeAttribute($attrName);
                }
            }
        }

        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private static function isSafeHrefUri(string $uri): bool
    {
        if ($uri === '' || $uri === '#') {
            return true;
        }

        $decoded = html_entity_decode($uri, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $decoded) ?? '';

        if (str_starts_with($normalized, '/') && !str_starts_with($normalized, '//')) {
            return true;
        }
        if (str_starts_with($normalized, '#')) {
            return true;
        }

        return (bool) preg_match('/^(https?:|mailto:)/i', $normalized);
    }

    private static function isSafeImageSrcUri(string $uri): bool
    {
        if ($uri === '') {
            return false;
        }

        $decoded = html_entity_decode($uri, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $decoded) ?? '';

        if (str_starts_with($normalized, '/') && !str_starts_with($normalized, '//')) {
            return true;
        }

        return (bool) preg_match('/^https?:\/\//i', $normalized);
    }
}
