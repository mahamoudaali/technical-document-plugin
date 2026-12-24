/** Text helpers shared by every stage. No DOM and no PDF.js here, so they can be unit-tested on their own. */

/** An error with a stable code. The admin screen maps the code to a translated sentence; the message is never shown raw. */
export class ConversionError extends Error {
	constructor( code, detail = '' ) {
		super( detail || code );
		this.name = 'ConversionError';
		this.code = code;
	}
}

export const GREEK = /[\u0370-\u03ff\u1f00-\u1fff]/;
const GREEK_G = /[\u0370-\u03ff\u1f00-\u1fff]/g;
const LATIN_G = /[A-Za-z]/g;

export const cleanWs = ( s ) => ( s || '' ).replace( /[\s\u00a0\u2000-\u200b\u202f\u3000]+/g, ' ' ).trim();

/** Remove characters that are never legitimate document text (C0/C1 controls, lone surrogates, non-characters). */
export function cleanText( s ) {
	return ( s || '' )
		// eslint-disable-next-line no-control-regex -- removing control characters is the purpose of this line
		.replace( /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f\ufffe\uffff]/g, '' )
		.replace( /[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/g, '\ufffd' )
		.replace( /[\t\n\r]/g, ' ' )
		.replace( /\u00ad/g, '' )
		.normalize( 'NFC' );
}

/**
 * U+00B5 (micro sign) and U+03BC (Greek mu) look identical. Many Greek fonts map mu to the micro sign, which breaks
 * search and screen readers. It is only changed when a neighbour is Greek, so a real unit such as "5 µm" is kept.
 */
export function fixGreekMu( s ) {
	return s.replace( /\u00b5/g, ( m, i ) => ( GREEK.test( s[ i - 1 ] || '' ) || GREEK.test( s[ i + 1 ] || '' ) ? '\u03bc' : m ) );
}

/** Majority script decides the language; `mixed` is true when both scripts carry real weight. */
export function detectLanguage( text ) {
	const g = ( text.match( GREEK_G ) || [] ).length;
	const l = ( text.match( LATIN_G ) || [] ).length;
	const r = g + l ? g / ( g + l ) : 0;
	return { lang: r >= 0.5 ? 'el' : 'en', mixed: r > 0.15 && r < 0.85 };
}

/** Case- and accent-insensitive form. Used ONLY to compare; it is never written to the document. */
export function fold( s ) {
	return ( s || '' ).normalize( 'NFD' ).replace( /\p{Mn}/gu, '' ).toLowerCase().replace( /ς/g, 'σ' );
}

export const tokens = ( s ) => fold( s ).match( /[\p{L}\p{N}]+/gu ) || [];

/** Digits become "#", so "- 1 -" and "- 2 -" compare equal. */
export const furnitureKey = ( s ) => fold( cleanWs( s ) ).replace( /\d+/g, '#' );

export const runsText = ( runs ) => ( runs || [] ).map( ( r ) => r.text ).join( '' );

export const run = ( text, o = {} ) => ( { text, bold: !! o.bold, italic: !! o.italic, sup: !! o.sup, href: o.href || null } );

const sameFormat = ( a, b ) => a.bold === b.bold && a.italic === b.italic && a.sup === b.sup && a.href === b.href;

/** Merge neighbours with equal formatting, collapse whitespace, trim the ends. Text is otherwise untouched. */
export function tidyRuns( runs ) {
	const out = [];
	for ( const r of runs ) {
		if ( ! r.text ) {
			continue;
		}
		const last = out[ out.length - 1 ];
		// White space takes the formatting of what precedes it, otherwise "bold bold" fragments into three runs.
		if ( last && ( sameFormat( last, r ) || ( ! r.text.trim() && ! last.sup && ! last.href ) ) ) {
			last.text += r.text;
		} else {
			out.push( { ...r } );
		}
	}
	const merged = [];
	for ( const r of out ) {
		const last = merged[ merged.length - 1 ];
		if ( last && sameFormat( last, r ) ) {
			last.text += r.text;
		} else {
			merged.push( r );
		}
	}
	let open = true; // true while the text so far ends in white space
	for ( const r of merged ) {
		r.text = r.text.replace( /[ \u00a0]+/g, ' ' );
		if ( open ) {
			r.text = r.text.replace( /^ /, '' );
		}
		if ( r.text ) {
			open = r.text.endsWith( ' ' );
		}
	}
	const kept = merged.filter( ( r ) => r.text );
	while ( kept.length ) {
		const last = kept[ kept.length - 1 ];
		last.text = last.text.replace( / $/, '' );
		if ( last.text ) {
			break;
		}
		kept.pop();
	}
	return kept;
}

/** Drop the first n characters of a run list (used to take a list marker off its text). */
export function dropChars( runs, n ) {
	const out = [];
	for ( const r of runs ) {
		if ( n >= r.text.length ) {
			n -= r.text.length;
		} else {
			out.push( { ...r, text: r.text.slice( n ) } );
			n = 0;
		}
	}
	return tidyRuns( out );
}

export function mode( values, weight = () => 1 ) {
	const m = new Map();
	values.forEach( ( v ) => m.set( v.key ?? v, ( m.get( v.key ?? v ) || 0 ) + weight( v ) ) );
	return [ ...m ].sort( ( a, b ) => b[ 1 ] - a[ 1 ] )[ 0 ]?.[ 0 ];
}

export const median = ( a ) => ( a.length ? [ ...a ].sort( ( x, y ) => x - y )[ a.length >> 1 ] : 0 );

export const SAFE_HREF = /^(https?:\/\/|mailto:|tel:)/i;
