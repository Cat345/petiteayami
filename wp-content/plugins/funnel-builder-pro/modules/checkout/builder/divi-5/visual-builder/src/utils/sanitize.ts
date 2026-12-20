import DOMPurify from 'dompurify';

/**
 * The previews are server-rendered checkout forms and carts, so the form controls, inline SVG, <style> and
 * data-* attributes DOMPurify allows by default must survive. FORCE_BODY keeps a leading <style>; `target`
 * keeps the links that open in a new tab; cart_key, attr-expend, attr-collaps and form are attributes the
 * checkout markup itself carries. Scripts, event handlers and javascript: URLs are stripped.
 */
const DEFAULT_OPTIONS = {
  ADD_ATTR: ['target', 'cart_key', 'attr-expend', 'attr-collaps', 'form'],
  FORCE_BODY: true,
};

const CACHE_LIMIT = 10;
const cache: Record<string, string> = Object.create(null);
const cacheKeys: string[] = [];

/**
 * Sanitize HTML before it is injected with dangerouslySetInnerHTML or innerHTML.
 *
 * A preview re-renders on every attribute change while the markup stays the same, so the result for the
 * last few inputs is kept.
 *
 * @param html    Markup; null and undefined give an empty string.
 * @param options Optional DOMPurify config, merged over the defaults.
 */
export const sanitizeHTML = (html: unknown, options?: Record<string, unknown>): string => {
  const input = html == null ? '' : String(html);
  if (options) {
    return String(DOMPurify.sanitize(input, { ...DEFAULT_OPTIONS, ...options }));
  }
  if (input in cache) {
    return cache[input];
  }
  const output = String(DOMPurify.sanitize(input, DEFAULT_OPTIONS));
  if (cacheKeys.length >= CACHE_LIMIT) {
    delete cache[cacheKeys.shift() as string];
  }
  cache[input] = output;
  cacheKeys.push(input);
  return output;
};

/**
 * Make CSS text safe for the inside of a <style> element, which the browser reads as raw text until the
 * first closing tag: a value that carries `</style>` would otherwise end the element and start markup.
 * DOMPurify is not used here, it escapes `>` and would break child selectors.
 *
 * @param css CSS text; null and undefined give an empty string.
 */
export const sanitizeCSS = (css: unknown): string =>
  (css == null ? '' : String(css)).replace(/<(?=\/\s*style)/gi, '');
