import DOMPurify from 'dompurify'

const GA_TRACKING_ID_REGEX = /^(G-[A-Z0-9]{4,20}|UA-\d{4,10}-\d{1,4})$/

const ALLOWED_HTML_TAGS = [
  'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
  'b', 'strong', 'i', 'em', 'u', 's', 'del', 'strike',
  'ul', 'ol', 'li', 'blockquote', 'hr', 'br',
  'a', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
  'code', 'pre', 'span', 'div', 'sub', 'sup', 'figure', 'figcaption',
]

const ALLOWED_HTML_ATTR = [
  'href', 'target', 'rel', 'src', 'alt', 'title',
  'width', 'height', 'loading', 'class', 'colspan', 'rowspan',
]

/**
 * Sanitize rich HTML content using DOMPurify with a strict allowlist before binding to `v-html`.
 */
export function sanitizeHtml(dirty?: string | null): string {
  if (!dirty) return ''

  return DOMPurify.sanitize(dirty, {
    ALLOWED_TAGS: ALLOWED_HTML_TAGS,
    ALLOWED_ATTR: ALLOWED_HTML_ATTR,
    ALLOW_DATA_ATTR: false,
    FORBID_TAGS: ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'canvas'],
    FORBID_ATTR: ['style', 'onerror', 'onload', 'onclick', 'onmouseover', 'srcdoc', 'formaction'],
    ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto):|\/[^/]|#)/i,
  })
}

/**
 * Extract plain text from HTML without executing inline event handlers (`DOMParser` instead of `innerHTML`).
 */
export function stripHtmlSafe(html?: string | null): string {
  if (!html) return ''
  const doc = new DOMParser().parseFromString(html, 'text/html')
  return doc.body.textContent || ''
}

/**
 * Validate Google Analytics 4 / Universal Analytics Tracking ID format.
 */
export function isValidGaTrackingId(trackingId?: string | null): boolean {
  if (!trackingId) return false
  return GA_TRACKING_ID_REGEX.test(trackingId.trim())
}

/**
 * Sanitize external link URLs before binding to `:href` (rejects `javascript:`, `vbscript:`, `data:`).
 */
export function safeExternalUrl(raw?: string | null): string {
  if (!raw) return '#'
  const trimmed = raw.trim()
  if (!trimmed) return '#'

  const normalized = trimmed.replace(/[\u0000-\u0020\u007F]+/g, '')
  if (/^(javascript|vbscript|data|file|blob):/i.test(normalized)) {
    return '#'
  }

  if (/^(https?:\/\/|mailto:)/i.test(trimmed)) {
    return trimmed
  }

  if (trimmed.startsWith('/') && !trimmed.startsWith('//')) {
    return trimmed
  }

  return '#'
}
