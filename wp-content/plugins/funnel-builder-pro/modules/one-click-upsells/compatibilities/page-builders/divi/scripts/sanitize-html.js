import DOMPurify from 'dompurify';

/**
 * Strip script, event handlers and javascript: URLs from markup before it is injected into the builder.
 * Inline SVG, style, class, data-* and form fields are kept, so previews look the same.
 */
const sanitizeHTML = (html, options) => DOMPurify.sanitize(html == null ? '' : String(html), {ADD_ATTR: ['target'], ...options});

export default sanitizeHTML;
