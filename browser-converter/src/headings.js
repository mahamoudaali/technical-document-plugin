/**
 * Stage 3: headings. Each line collects points from independent, named observations. The names are stored with the
 * result, so an editor or a reviewer can see WHY a line became a heading. No observation refers to a known document.
 */
import { runsText, cleanWs, fold } from './util.js';
import { sectionNumber, SENTENCE_END, CAPTION_RE, VERSION_LINE_RE, DATE_LINE_RE, TOC_LEADER_RE, plainUpper, ISSUE_DATE_RE } from './patterns.js';

export const ACCEPT = 4;
const STRONG = 6;

/** @returns {{score:number, reasons:string[], number:Object|null}} */
export function scoreLine( line, ctx ) {
	const text = cleanWs( runsText( line.runs ) );
	const number = sectionNumber( text );
	const reasons = [];
	let score = 0;
	const add = ( n, why ) => {
		score += n;
		reasons.push( why );
	};
	if ( line.zone || line.artifact || line.underRule && line.size < 0.97 * ctx.body || text.length < 2 || text.length > 220
		|| CAPTION_RE.test( text ) || VERSION_LINE_RE.test( text ) || DATE_LINE_RE.test( text ) || TOC_LEADER_RE.test( text ) || ISSUE_DATE_RE.test( text )
		|| ! /\p{L}{2}/u.test( text ) ) {
		return { score: 0, reasons: [ 'excluded' ], number };
	}
	const bold = line.bold >= 0.8;
	const ratio = line.size / ctx.body;
	if ( line.tagHeading ) {
		add( 3, 'tagged as a heading in the PDF' );
	}
	if ( ctx.outline.has( fold( text ).replace( /\s+/g, ' ' ) ) ) {
		add( 3, 'matches a bookmark' );
	}
	if ( line.shaded ) {
		add( 2, 'coloured bar behind the line' );
	}
	if ( bold ) {
		add( 2, 'bold' );
	}
	if ( ratio >= 1.3 ) {
		add( 3, 'much larger than body text' );
	} else if ( ratio >= 1.12 ) {
		add( 2, 'larger than body text' );
	}
	if ( number ) {
		add( { decimal: 2, keyword1: 3, keyword2: 3, keyword3: 3, roman: 1, letter: 1 }[ number.kind ], `section number "${ number.number }"` );
	}
	if ( ctx.gap > 0.6 * line.size ) {
		add( 1, 'space above' );
	}
	if ( line.x1 < ctx.right - 6 * line.size ) {
		add( 1, 'short line' );
	}
	if ( text.length <= 120 && plainUpper( text ) === text.normalize( 'NFD' ).replace( /\p{Mn}/gu, '' ) && /\p{Lu}{3}/u.test( text ) ) {
		add( 1, 'capitals' );
	}
	if ( SENTENCE_END.test( text ) && ! /[»")]\s*$/.test( text ) ) {
		add( -3, 'ends like a sentence' );
	}
	if ( ctx.prev && ctx.gap < 0.6 * line.size && ctx.prevText && ! SENTENCE_END.test( ctx.prevText ) && ctx.prev.x1 > ctx.right - 4 * line.size && ! line.shaded && ! line.tagHeading ) {
		add( -3, 'continues the sentence above' );
	}
	if ( /^\p{Ll}/u.test( text ) ) {
		add( -2, 'starts in lower case' );
	}
	// Numbering alone never makes a heading: legal references and numbered lists are numbered too.
	const visual = line.tagHeading || line.shaded || bold || ratio >= 1.12 || reasons.includes( 'matches a bookmark' ) || ( number && number.kind.startsWith( 'keyword' ) && score >= ACCEPT );
	return { score: visual ? score : Math.min( score, ACCEPT - 1 ), reasons, number };
}

/** @returns {Map<Object,Object>} line -> {score, reasons, number, continues} */
export function findHeadings( flow, body, outline ) {
	const lines = flow.filter( ( l ) => l.kind === 'line' );
	const main = lines.filter( ( l ) => ! l.zone && ! l.artifact );
	const right = Math.max( 0, ...main.map( ( l ) => l.x1 ) );
	const marks = new Set( outline.map( ( o ) => fold( cleanWs( o.title ) ) ) );
	const found = new Map();
	let prev = null;
	for ( const l of flow ) {
		if ( l.kind !== 'line' ) {
			prev = null;
			continue;
		}
		const gap = prev && prev.page === l.page ? l.y0 - prev.y1 : Infinity;
		const r = scoreLine( l, { body, right, gap, prev, prevText: prev && prev.page === l.page ? runsText( prev.runs ) : '', outline: marks } );
		const before = prev && found.get( prev );
		if ( before && ! r.number && r.reasons[ 0 ] !== 'excluded' && gap < 0.9 * l.size && Math.abs( l.size - prev.size ) <= 0.6 && Math.abs( l.bold - prev.bold ) < 0.3 && l.shaded === prev.shaded
			&& ( prev.x1 > right - 8 * l.size || l.tagHeading && prev.tagHeading || l.size >= 1.3 * body ) && ( l.bold >= 0.8 || l.shaded || l.tagHeading || l.size >= 1.12 * body ) ) {
			found.set( l, { ...before, continues: true } );
		} else if ( r.score >= ACCEPT ) {
			found.set( l, { ...r, continues: false } );
		}
		prev = l;
	}
	return found;
}

const signature = ( u ) => `${ Math.round( u.size * 2 ) }|${ u.bold >= 0.8 }|${ u.italic >= 0.8 }`;

/**
 * "4 Scope" has no full stop, so on its own it may be an amount. A line that already qualified as a heading by its
 * appearance, in a series that counts 1, 2, 3, is a numbered section.
 */
function numberBareIntegers( heads ) {
	const found = heads.map( ( u ) => [ u, u.head.number ? null : /^(\d{1,2})\s+(\p{Lu}.*)$/u.exec( cleanWs( runsText( u.runs ) ) ) ] ).filter( ( [ , m ] ) => m );
	if ( found.length > 1 && found.every( ( [ , m ], i ) => Number( m[ 1 ] ) === i + 1 ) ) {
		found.forEach( ( [ u, m ] ) => {
			u.head = { ...u.head, number: { kind: 'decimal', number: m[ 1 ], depth: 1, rest: m[ 2 ] } };
		} );
	}
}

/**
 * Hierarchy comes from the numbering when there is one, because it is what the author wrote. Tag levels are only
 * evidence that a line IS a heading: word processors often tag every heading "H1", even "3.2.1".
 */
export function assignLevels( heads, flags ) {
	const styleLevel = new Map();
	let decimal = 0, order = [];
	const rank = ( kind ) => {
		// The first kind of number seen is the outer one; a new kind opens a level below it.
		const at = order.indexOf( kind );
		if ( at >= 0 ) {
			order = order.slice( 0, at + 1 );
			return at + 1;
		}
		order.push( kind );
		return order.length;
	};
	numberBareIntegers( heads );
	for ( const u of heads ) {
		const n = u.head.number;
		if ( n?.kind === 'decimal' ) {
			const outer = order.filter( ( k ) => k !== 'decimal' && order.indexOf( k ) < ( order.includes( 'decimal' ) ? order.indexOf( 'decimal' ) : order.length ) && k.startsWith( 'keyword' ) ).length;
			if ( ! order.includes( 'decimal' ) ) {
				order.push( 'decimal' );
			} else {
				order = order.slice( 0, order.indexOf( 'decimal' ) + 1 );
			}
			u.level = outer + n.depth;
			decimal = u.level;
		} else if ( n ) {
			const at = rank( n.kind );
			// Lettered sections inside a decimal outline sit below its top level.
			u.level = order[ 0 ] === 'decimal' ? Math.max( 2, at ) : at;
			if ( n.kind === 'keyword1' ) {
				u.level = 1;
				order = [ 'keyword1' ];
			}
		} else {
			u.level = 0;
		}
		u.level = Math.min( u.level, 5 );
		if ( n && ! styleLevel.has( signature( u ) ) ) {
			styleLevel.set( signature( u ), u.level );
		}
	}
	const sizes = [ ...new Set( heads.filter( ( u ) => ! u.level ).map( ( u ) => Math.round( u.size * 2 ) / 2 ) ) ].sort( ( a, b ) => b - a );
	const numbered = heads.some( ( u ) => u.head.number );
	let last = 0;
	for ( const u of heads ) {
		u.number = u.head.number?.number || null;
		if ( ! u.level ) {
			u.level = styleLevel.get( signature( u ) ) || ( numbered ? Math.min( last + 1, 5 ) : Math.min( sizes.indexOf( Math.round( u.size * 2 ) / 2 ) + 1, 5 ) );
			styleLevel.set( signature( u ), u.level ); // headings that look the same share a level
			flags.push( { code: 'heading_level_inferred', severity: 'warning', page: u.page, detail: cleanWs( runsText( u.runs ) ).slice( 0, 80 ), message: `The level of the heading "${ cleanWs( runsText( u.runs ) ).slice( 0, 80 ) }" was inferred from its appearance. Check the hierarchy.` } );
		}
		if ( u.level > last + 1 && last ) {
			// A skipped level is reported, not repaired: the numbering is the author's.
			flags.push( { code: 'heading_level_skipped', severity: 'warning', page: u.page, detail: cleanWs( runsText( u.runs ) ).slice( 0, 80 ), message: `The heading "${ cleanWs( runsText( u.runs ) ).slice( 0, 80 ) }" skips a level.` } );
		}
		u.confidence = Math.min( 0.98, 0.5 + 0.08 * u.head.score );
		if ( u.head.score < STRONG ) {
			flags.push( { code: 'heading_uncertain', severity: 'warning', page: u.page, detail: cleanWs( runsText( u.runs ) ).slice( 0, 80 ), message: `"${ cleanWs( runsText( u.runs ) ).slice( 0, 80 ) }" was treated as a heading (${ u.head.reasons.join( ', ' ) }). Confirm it.` } );
		}
		last = u.level;
	}
	const counters = new Map();
	for ( const u of heads ) {
		if ( u.head.number?.kind !== 'decimal' ) {
			continue;
		}
		const parts = u.number.split( '.' ).map( Number ), key = parts.slice( 0, -1 ).join( '.' );
		const before = counters.get( key );
		if ( before !== undefined && parts.at( -1 ) > before + 1 ) {
			flags.push( { code: 'numbering_gap', severity: 'info', page: u.page, detail: `${ [ ...parts.slice( 0, -1 ), before ].join( '.' ) } → ${ u.number }`, message: `The numbering jumps from ${ [ ...parts.slice( 0, -1 ), before ].join( '.' ) } to ${ u.number }. It was kept as in the original.` } );
		}
		counters.set( key, parts.at( -1 ) );
		[ ...counters.keys() ].filter( ( k ) => k.startsWith( u.number + '.' ) || k === u.number ).forEach( ( k ) => counters.delete( k ) );
	}
	return decimal;
}
