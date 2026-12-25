/**
 * Records what the browser converter returns for the demonstration PDF files, so a populated Playground can start without
 * waiting for somebody to click through six imports: node demo/record-results.mjs [--check]
 * The recorded results take the same server route as a live import (validation, matching, draft, publication).
 */
import { readdir, readFile, writeFile } from 'node:fs/promises';
import { convertFile } from '../browser-converter/scripts/node-convert.mjs';

const dir = new URL( './', import.meta.url );
let stale = 0;
for ( const name of ( await readdir( new URL( 'files/', dir ) ) ).filter( ( f ) => f.endsWith( '.pdf' ) ) ) {
	const out = new URL( `results/${ name.replace( '.pdf', '.json' ) }`, dir );
	const now = JSON.stringify( await convertFile( new URL( `files/${ name }`, dir ) ) ) + '\n';
	if ( ! process.argv.includes( '--check' ) ) {
		await writeFile( out, now );
	} else if ( ( await readFile( out, 'utf8' ).catch( () => '' ) ) !== now ) {
		stale++;
		console.error( `demo/results is out of date for ${ name }. Run: node demo/record-results.mjs` );
	}
}
process.exitCode = stale ? 1 : 0;
