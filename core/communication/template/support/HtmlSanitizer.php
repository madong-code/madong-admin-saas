<?php
declare(strict_types=1);

namespace core\communication\template\support;

/**
 * 站内信 HTML 白名单清洗
 *
 * 基础排版白名单；移除脚本、内联事件与危险协议 URL。
 * ext-dom 不可用时降级为实体转义，宁可显示源码也不放行风险 HTML。
 */
final class HtmlSanitizer
{
    /** 允许保留的标签 */
    private const ALLOWED_TAGS = [
        'p', 'span', 'strong', 'b', 'em', 'i', 'br', 'ul', 'ol', 'li',
        'a', 'code', 'pre', 'div', 'blockquote',
    ];

    /** 允许保留的属性 */
    private const ALLOWED_ATTRS = ['href', 'title', 'class'];

    /** 必须整节点移除的标签 */
    private const DROP_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'input', 'button'];

    public static function sanitize(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }
        if (!class_exists(\DOMDocument::class)) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument('1.0', 'UTF-8');
        $wrapped  = '<div id="__sanitize_root__">' . $html . '</div>';
        $loaded   = $document->loadHTML('<?xml encoding="UTF-8"?>' . $wrapped, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//*[@id="__sanitize_root__"]');
        $root  = $nodes && $nodes->length > 0 ? $nodes->item(0) : null;
        if (!$root) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        self::cleanNode($root);
        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }
        return $result;
    }

    private static function cleanNode(\DOMNode $node): void
    {
        if (!$node instanceof \DOMElement) {
            return;
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_TAGS, true)) {
            $node->parentNode?->removeChild($node);
            return;
        }

        /** @var \DOMAttr[] $attributes */
        $attributes = [];
        foreach ($node->attributes as $attribute) {
            $attributes[] = $attribute;
        }
        foreach ($attributes as $attribute) {
            $name = strtolower($attribute->name);
            if (!in_array($name, self::ALLOWED_ATTRS, true)) {
                $node->removeAttributeNode($attribute);
                continue;
            }
            if ($name === 'href' && !self::isSafeUrl($attribute->value)) {
                $node->removeAttributeNode($attribute);
            }
        }

        if (!in_array($tag, self::ALLOWED_TAGS, true)) {
            self::unwrap($node);
            return;
        }

        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            if ($child instanceof \DOMElement) {
                self::cleanNode($child);
            } elseif ($child instanceof \DOMComment) {
                $node->removeChild($child);
            }
        }
    }

    /**
     * 不允许的标签保留文本内容，但不保留标签本身
     */
    private static function unwrap(\DOMElement $node): void
    {
        $parent = $node->parentNode;
        if (!$parent) {
            return;
        }
        while ($node->firstChild) {
            $parent->insertBefore($node->firstChild, $node);
        }
        $parent->removeChild($node);
    }

    private static function isSafeUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, '/')) {
            return true;
        }
        return (bool)preg_match('/^(https?:|mailto:)/i', $url);
    }
}
