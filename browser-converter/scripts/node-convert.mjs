/** Convert a PDF outside the browser (tests and evaluation only): node scripts/node-convert.mjs in.pdf > ir.json */
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import * as pdfjs from 'pdfjs-dist/legacy/build/pdf.mjs';
import { convert } from '../src/convert.js';

const root = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '../node_modules/pdfjs-dist/' );
export const NODE_OPTIONS = { cMapUrl: root + 'cmaps/', cMapPacked: true, standardFontDataUrl: root + 'standard_fonts/', wasmUrl: root + 'wasm/' };
export const convertFile = async ( file, extra = {} ) => convert( pdfjs, new Uint8Array( await readFile( file ) ), { options: NODE_OPTIONS, ...extra } );
export { pdfjs };

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.stdout.write( JSON.stringify( await convertFile( process.argv[ 2 ] ), null, 1 ) );
}
