import DOMPurify from 'dompurify';

/**
 * Sanitise an HTML string before it is injected with dangerouslySetInnerHTML. DOMPurify's default
 * profile: scripts, event handlers and javascript: URLs go; markup, inline SVG, style, class and
 * data-* stay, so the visual builder preview looks the same.
 *
 * @param html    The HTML to sanitise.
 * @param options Extra DOMPurify options.
 * @return Sanitised HTML.
 */
export const sanitizeHTML = (html: unknown, options?: DOMPurify.Config): string =>
  String(
    DOMPurify.sanitize(html == null ? '' : String(html), {
      ADD_ATTR: ['target'],
      ...options,
    })
  );
