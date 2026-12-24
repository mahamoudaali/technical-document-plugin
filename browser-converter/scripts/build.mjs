/**
 * Copies the pinned PDF.js release into the plugin and bundles our converter.
 *   npm run build         write the files
 *   npm run check-build   fail when the committed files differ from what this source and lockfile produce
 */
import { createHash } from 'node:crypto';
import { cp, mkdir, readFile, readdir, rm, writeFile, mkdtemp } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

const here = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const lib = path.join( here, 'node_modules/pdfjs-dist' );
const target = path.join( here, '../technical-document-publisher/assets/pdf' );
const check = process.argv.includes( '--check' );
const { version } = JSON.parse( await readFile( path.join( lib, 'package.json' ), 'utf8' ) );
const out = check ? await mkdtemp( path.join( tmpdir(), 'tdp-' ) ) : target;

if ( ! check ) {
	await rm( out, { recursive: true, force: true } );
}
// The version is part of the folder name, so a browser can never mix files of two releases from its cache.
const vendor = path.join( out, `pdfjs-${ version }` );
await mkdir( vendor, { recursive: true } );
// ".js" instead of ".mjs": many web servers send .mjs as text/plain, and browsers then refuse to run it as a module.
const strip = async ( from, to ) => writeFile( path.join( vendor, to ), ( await readFile( path.join( lib, 'legacy/build', from ), 'utf8' ) ).replace( /\n?\/\/# sourceMappingURL=.*\s*$/, '\n' ) );
await strip( 'pdf.min.mjs', 'pdf.min.js' );
await strip( 'pdf.worker.min.mjs', 'pdf.worker.min.js' );
await cp( path.join( lib, 'LICENSE' ), path.join( vendor, 'LICENSE' ) );
await cp( path.join( lib, 'cmaps' ), path.join( vendor, 'cmaps' ), { recursive: true } );
await cp( path.join( lib, 'standard_fonts' ), path.join( vendor, 'standard_fonts' ), { recursive: true } );
await cp( path.join( lib, 'iccs' ), path.join( vendor, 'iccs' ), { recursive: true } );
// quickjs is PDF.js's engine for JavaScript inside PDFs. It is left out on purpose: that code can then never run.
await cp( path.join( lib, 'wasm' ), path.join( vendor, 'wasm' ), { recursive: true, filter: ( f ) => ! /quickjs/i.test( f ) } );

const banner = { js: '/* Technical Document Publisher: generated from browser-converter/src. Edit the source, then run "npm run build" there. */' };
await build( { entryPoints: [ path.join( here, 'src/worker.js' ) ], outfile: path.join( out, 'converter.worker.js' ), bundle: true, format: 'esm', target: 'es2022', charset: 'utf8', legalComments: 'none', banner, logLevel: 'warning' } );
await build( { entryPoints: [ path.join( here, 'src/client.js' ) ], outfile: path.join( out, 'client.js' ), bundle: true, format: 'iife', target: 'es2020', charset: 'utf8', legalComments: 'none', banner, logLevel: 'warning' } );

const list = async ( dir, base = dir ) => ( await Promise.all( ( await readdir( dir, { withFileTypes: true } ) ).map( ( e ) => ( e.isDirectory() ? list( path.join( dir, e.name ), base ) : path.relative( base, path.join( dir, e.name ) ) ) ) ) ).flat().sort();
const sum = async ( root ) => Object.fromEntries( await Promise.all( ( await list( root ) ).filter( ( f ) => f !== 'manifest.json' ).map( async ( f ) => [ f.split( path.sep ).join( '/' ), createHash( 'sha256' ).update( await readFile( path.join( root, f ) ) ).digest( 'hex' ) ] ) ) );
const files = await sum( out );
const manifest = JSON.stringify( { pdfjs: version, folder: `pdfjs-${ version }`, files }, null, '\t' ) + '\n';

if ( check ) {
	const now = await sum( target );
	const wrong = [ ...new Set( [ ...Object.keys( files ), ...Object.keys( now ) ] ) ].filter( ( f ) => files[ f ] !== now[ f ] );
	await rm( out, { recursive: true, force: true } );
	if ( wrong.length || manifest !== await readFile( path.join( target, 'manifest.json' ), 'utf8' ) ) {
		console.error( 'assets/pdf is out of date or was edited by hand:\n' + wrong.join( '\n' ) );
		process.exit( 1 );
	}
	console.log( `assets/pdf matches the source and pdfjs-dist ${ version } (${ Object.keys( files ).length } files).` );
} else {
	await writeFile( path.join( out, 'manifest.json' ), manifest );
	console.log( `Built ${ Object.keys( files ).length } files with pdfjs-dist ${ version }.` );
}
