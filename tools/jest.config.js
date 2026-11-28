const defaultConfig = require( '@wordpress/jest-preset-default' );

module.exports = {
	...defaultConfig,
	rootDir: require( 'path' ).resolve( __dirname, '..' ),
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
	setupFilesAfterEnv: [
		...( defaultConfig.setupFilesAfterEnv || [] ),
		'<rootDir>/tests/jest.setup.js',
	],
};
