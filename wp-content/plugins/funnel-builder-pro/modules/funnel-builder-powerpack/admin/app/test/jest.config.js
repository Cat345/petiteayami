/**
 * Jest config for the admin app's unit tests (npm run test:unit). Jest,
 * babel-jest and the babel preset come with @wordpress/scripts; the node
 * environment replaces its jsdom preset, which these tests do not need.
 */
module.exports = {
	rootDir: '../../..',
	roots: [ '<rootDir>/admin/app/test' ],
	testEnvironment: 'node',
	// Jest 25 resolves no package `exports`, which React Router 7 uses for its subpaths.
	moduleNameMapper: {
		'^react-router/dom$':
			'<rootDir>/node_modules/react-router/dist/development/dom-export.js',
	},
	transform: {
		'\\.js$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
};
