/**
 * The route paths the `?path=` router accepts: plain `/a/b` segments only, no
 * `.` or `..` segment, no leading `//`.
 *
 * @param {*} path Value of the `path` query argument.
 * @return {string} The path when it is plain, otherwise `/`.
 */
export function getSafeRoutePath( path ) {
	if (
		typeof path !== 'string' ||
		! /^\/[A-Za-z0-9_\-./~]*$/.test( path ) ||
		path.startsWith( '//' ) ||
		path
			.split( '/' )
			.some( ( segment ) => segment === '.' || segment === '..' )
	) {
		return '/';
	}
	return path;
}
