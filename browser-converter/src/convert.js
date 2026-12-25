/** Public entry point. Runs unchanged in a Web Worker and in Node.js (tests). */
import { extract } from './extract.js';
import { normalize } from './normalize.js';
import { ConversionError } from './util.js';

export const CONVERTER_VERSION = '1.0.0';
export const DEFAULT_LIMITS = { bytes: 50 * 1048576, pages: 300, chars: 5e6, images: 60, millis: 180000 };

/** A page with (almost) no characters is a picture of text. This converter does not do OCR and must say so. */
export function checkTextLayer( raw ) {
	const empty = raw.pages.filter( ( p ) => p.items.reduce( ( s, i ) => s + i.text.trim().length, 0 ) < 20 );
	const letters = raw.pages.flatMap( ( p ) => p.items.map( ( i ) => i.text ) ).join( '' );
	const good = ( letters.match( /[\p{L}\p{N}]/gu ) || [] ).length;
	const bad = ( letters.match( /[\ufffd\ue000-\uf0a6\uf0a8-\uf0b6\uf0b8-\uf0d7\uf0d9-\uf0fb\uf0fd-\uf8ff]/g ) || [] ).length;
	if ( good < 20 ) {
		throw new ConversionError( bad > 20 ? 'UNREADABLE_TEXT' : 'NO_TEXT' );
	}
	if ( bad > 0.1 * ( good + bad ) ) {
		throw new ConversionError( 'UNREADABLE_TEXT' );
	}
	const scanned = empty.filter( ( p ) => p.pictures.some( ( i ) => i.fullPage || ( i.x1 - i.x0 ) * ( i.y1 - i.y0 ) > 0.4 * p.width * p.height ) );
	// A mixed file would lose whole pages. Refusing is safer than a draft that looks complete.
	if ( scanned.length && scanned.length >= 0.5 * raw.pages.length ) {
		throw new ConversionError( 'NO_TEXT' );
	}
	return scanned.map( ( p ) => p.page );
}

export async function convert( pdfjs, bytes, { options = {}, limits = {}, progress = () => {}, renderer = null } = {} ) {
	const lim = { ...DEFAULT_LIMITS, ...limits };
	if ( ! bytes.length ) {
		throw new ConversionError( 'EMPTY_FILE' );
	}
	if ( bytes.length > lim.bytes ) {
		throw new ConversionError( 'FILE_TOO_LARGE' );
	}
	if ( ! String.fromCharCode( ...bytes.subarray( 0, 1024 ) ).includes( '%PDF-' ) ) {
		throw new ConversionError( 'NOT_PDF' );
	}
	progress( 'reading', 0, 0 );
	const raw = await extract( pdfjs, bytes, options, lim, ( n, total ) => progress( 'extracting', n, total ), renderer );
	const scanned = checkTextLayer( raw );
	progress( 'sections', 0, 0 );
	const ir = normalize( raw, CONVERTER_VERSION );
	scanned.forEach( ( page ) => ir.flags.unshift( { code: 'page_without_text', severity: 'error', page, message: 'This page is a picture without selectable text. Its content is NOT in the draft. Add it by hand or run OCR on the PDF first.' } ) );
	return ir;
}
