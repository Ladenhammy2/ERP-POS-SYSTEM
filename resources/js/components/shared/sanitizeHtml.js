import DOMPurify from 'dompurify';

// Matches App\Services\HtmlSanitizer — only the markup the shared
// RichTextEditor (TipTap) can produce, plus safe links.
const ALLOWED_TAGS = [
    'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike',
    'ul', 'ol', 'li', 'blockquote', 'hr', 'h1', 'h2', 'h3', 'h4', 'a',
];
const ALLOWED_ATTR = ['href', 'target', 'rel', 'title', 'style'];

// http/https/mailto absolute URLs, plus relative/fragment URLs. No
// javascript:, data:, vbscript:, or other executable schemes.
const ALLOWED_URI_REGEXP = /^(?:(?:https?|mailto):|[^a-z]|[a-z+.-]+(?:[^a-z+.-:]|$))/i;

DOMPurify.addHook('uponSanitizeAttribute', (node, data) => {
    if (data.attrName === 'style') {
        const m = /text-align\s*:\s*(left|right|center|justify)/i.exec(data.attrValue);
        if (m) {
            data.attrValue = `text-align: ${m[1].toLowerCase()};`;
        } else {
            data.keepAttr = false;
        }
    }
});

DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A' && node.getAttribute('target') === '_blank') {
        node.setAttribute('rel', 'noreferrer noopener');
    }
});

export function sanitizeHtml(html) {
    if (html === null || html === undefined || html === '') {
        return '';
    }
    return DOMPurify.sanitize(String(html), {
        ALLOWED_TAGS,
        ALLOWED_ATTR,
        ALLOWED_URI_REGEXP,
    });
}
