/**
 * CommunityHub — ESLint flat config.
 *
 * The WordPress recommended preset is bridged through the eslintrc
 * compatibility layer so ESLint 8 and 9 resolve it identically (the build
 * matrix pins @wordpress/scripts, while contributor environments may run
 * either ESLint). Linted sources: the React admin app and the frontend
 * islands loader (CODING_STANDARDS.md §4).
 *
 * @package CommunityHub
 */
const { FlatCompat } = require( '@eslint/eslintrc' );

const compat = new FlatCompat( {
	baseDirectory: __dirname,
} );

module.exports = [
	{
		ignores: [
			'node_modules/**',
			'vendor/**',
			'assets/admin-build/**',
		],
	},
	...compat.extends( 'plugin:@wordpress/eslint-plugin/recommended' ),
	{
		rules: {
			// The plugin ships its own text domain; enforce it on every __() call.
			'@wordpress/i18n-text-domain': [
				'error',
				{
					allowedTextDomain: 'communityhub',
				},
			],
		},
	},
];
