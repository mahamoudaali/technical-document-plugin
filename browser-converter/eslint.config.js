import js from '@eslint/js';
import globals from 'globals';

export default [
	js.configs.recommended,
	{ files: [ 'src/**/*.js' ], languageOptions: { ecmaVersion: 2024, sourceType: 'module', globals: globals.worker } },
	{ files: [ 'src/client.js' ], languageOptions: { globals: globals.browser } },
	{ files: [ 'scripts/**/*.mjs', 'test/**/*.mjs', 'eslint.config.js' ], languageOptions: { ecmaVersion: 2024, sourceType: 'module', globals: globals.node } },
	{ rules: { eqeqeq: 'error', 'no-eval': 'error', 'no-implied-eval': 'error', 'no-new-func': 'error', 'prefer-const': 'error' } },
];
