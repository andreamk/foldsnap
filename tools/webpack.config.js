const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );
const CopyPlugin = require( 'copy-webpack-plugin' );
const projectRoot = path.resolve( __dirname, '..' );

module.exports = {
	...defaultConfig,
	entry: {
		'foldsnap-admin': path.resolve( projectRoot, 'views/js/index.js' ),
		'foldsnap-feedback': path.resolve(
			projectRoot,
			'views/js/feedback.js'
		),
		'foldsnap-settings': path.resolve(
			projectRoot,
			'views/js/settings.js'
		),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( projectRoot, 'assets/js' ),
	},
	plugins: [
		...( defaultConfig.plugins || [] ),
		new CopyPlugin( {
			patterns: [
				{
					from: path.resolve(
						projectRoot,
						'views/js/foldsnap-dragdrop.js'
					),
					to: path.resolve(
						projectRoot,
						'assets/js/foldsnap-dragdrop.js'
					),
				},
			],
		} ),
	],
};
