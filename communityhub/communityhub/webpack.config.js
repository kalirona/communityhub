/**
 * CommunityHub — webpack config.
 *
 * Extends the @wordpress/scripts default with the documented admin entry
 * point (assets/admin-src/index.tsx → assets/admin-build/index.js,
 * TECHNICAL_ARCHITECTURE.md §13) and an explicit output path so the build
 * artifact matches the AssetLoader registration.
 *
 * @package CommunityHub
 */
const config = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...config,
	entry: {
		index: './assets/admin-src/index.tsx',
	},
	output: {
		...config.output,
		path: path.resolve( __dirname, 'assets/admin-build' ),
	},
};
