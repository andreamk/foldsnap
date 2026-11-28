const wpPlugin = require( '@wordpress/eslint-plugin' );
const jestPlugin = require( 'eslint-plugin-jest' );
const globals = require( 'globals' );

const wordpressDefinedTypes = wpPlugin.configs.recommended.flatMap(
	( config ) =>
		config.rules?.[ 'jsdoc/no-undefined-types' ]?.[ 1 ]?.definedTypes || []
);

module.exports = [
	{
		ignores: [
			'assets/**',
			'**/node_modules/**',
			'tools/tmp/**',
			'vendor/**',
		],
	},
	{ files: [ '**/*.jsx' ] },
	...wpPlugin.configs.recommended,
	{
		languageOptions: {
			parserOptions: {
				requireConfigFile: false,
				babelOptions: {
					presets: [
						require.resolve( '@wordpress/babel-preset-default' ),
					],
				},
			},
		},
		rules: {
			'no-unused-vars': 'error',
			'no-console': 'error',
			'jsdoc/no-undefined-types': [
				'error',
				{ definedTypes: [ ...wordpressDefinedTypes, 'JSX.Element' ] },
			],
		},
	},
	{
		...jestPlugin.configs[ 'flat/recommended' ],
		files: [ '**/__tests__/**/*.{js,jsx}', '**/*.test.{js,jsx}' ],
	},
	{
		files: [ 'tools/*.{js,cjs}' ],
		languageOptions: {
			globals: globals.node,
		},
	},
];
