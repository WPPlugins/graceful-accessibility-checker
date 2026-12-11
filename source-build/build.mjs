/**
 * Build Graceful Accessibility Checker assets.
 *
 * - build/runner.js   scan runner (admin and editor)
 * - build/editor.js   block editor sidebar + pre-publish panel
 * - build/admin.js    Overview / Content scan / notices
 * - build/scanner.js  axe-core 4.14 (verbatim, licence header kept) + our rules and collectors.
 *                     Injected only into the scan iframe.
 * - build/*.css       admin and editor styles
 * - build/*.asset.php dependency + version manifests
 * - assets/data/axe-rules.json  axe rule metadata (fallback docs)
 *
 * Output is not identifier-minified so translation calls stay readable.
 * Usage: node build.mjs <plugin directory>  (development checkout: npm run build; plugin package: see source-build/README.md)
 */
import { build } from 'esbuild';
import { createHash } from 'node:crypto';
import { mkdir, readFile, writeFile, copyFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire( import.meta.url );
const root = path.resolve( process.argv[ 2 ] || 'graceful-accessibility-checker' );
const src = path.join( root, 'src' );
const out = path.join( root, 'build' );

await mkdir( out, { recursive: true } );
await mkdir( path.join( root, 'assets/data' ), { recursive: true } );
await mkdir( path.join( out, 'licenses/axe-core' ), { recursive: true } );

const common = {
	absWorkingDir: root,
	bundle: true,
	format: 'iife',
	target: [ 'es2019' ],
	legalComments: 'inline',
	jsx: 'transform',
	jsxFactory: 'wp.element.createElement',
	jsxFragment: 'wp.element.Fragment',
	loader: { '.js': 'jsx' },
	charset: 'utf8',
	write: false,
};

const entries = {
	runner: { file: 'runner/index.js', deps: [ 'wp-api-fetch', 'wp-hooks', 'wp-i18n' ] },
	editor: {
		file: 'editor/index.js',
		deps: [ 'graceac-runner', 'wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins' ],
	},
	admin: { file: 'admin/index.js', deps: [ 'graceac-runner', 'wp-a11y', 'wp-api-fetch', 'wp-i18n' ] },
};

const php = ( deps, version ) =>
	"<?php defined( 'ABSPATH' ) || exit; return array( 'dependencies' => array( " +
	deps.map( ( d ) => `'${ d }'` ).join( ', ' ) +
	` ), 'version' => '${ version }' );\n`;
const ver = ( buf ) => createHash( 'sha1' ).update( buf ).digest( 'hex' ).slice( 0, 20 );

for ( const [ name, e ] of Object.entries( entries ) ) {
	const res = await build( { ...common, entryPoints: [ path.join( src, e.file ) ] } );
	const code = Buffer.from( res.outputFiles[ 0 ].contents );
	await writeFile( path.join( out, name + '.js' ), code );
	await writeFile( path.join( out, name + '.asset.php' ), php( e.deps, ver( code ) ) );
}

// Scanner: axe-core verbatim (keeps its MPL-2.0 header) followed by our code.
const axePath = require.resolve( 'axe-core/axe.min.js' );
const axeCode = await readFile( axePath );
const scan = await build( { ...common, entryPoints: [ path.join( src, 'scanner/index.js' ) ] } );
const scanner = Buffer.concat( [ axeCode, Buffer.from( '\n' ), Buffer.from( scan.outputFiles[ 0 ].contents ) ] );
await writeFile( path.join( out, 'scanner.js' ), scanner );
await writeFile( path.join( out, 'scanner.asset.php' ), php( [], ver( scanner ) ) );
await copyFile( path.join( path.dirname( axePath ), 'LICENSE' ), path.join( out, 'licenses/axe-core/LICENSE.txt' ) );
await copyFile( path.join( path.dirname( axePath ), 'LICENSE-3RD-PARTY.txt' ), path.join( out, 'licenses/axe-core/LICENSE-3RD-PARTY.txt' ) );

// CSS.
for ( const css of [ 'admin/admin.css', 'editor/editor.css' ] ) {
	const res = await build( { absWorkingDir: root, entryPoints: [ path.join( src, css ) ], bundle: true, write: false, legalComments: 'inline' } );
	await writeFile( path.join( out, path.basename( css ) ), Buffer.from( res.outputFiles[ 0 ].contents ) );
}

// Axe rule metadata for fallback docs (rule IDs, help, help URLs and tags straight from axe.getRules()).
const axe = require( 'axe-core' );
const rules = axe.getRules().map( ( r ) => ( { id: r.ruleId, help: r.help, description: r.description, helpUrl: r.helpUrl, tags: r.tags } ) );
await writeFile(
	path.join( root, 'assets/data/axe-rules.json' ),
	JSON.stringify( { axe_version: axe.version, rules }, null, 1 ) + '\n'
);

console.log( `Built assets with axe-core ${ axe.version } (${ rules.length } rules).` );
