/**
 * Stage 2b: positioned text -> lines -> reading order -> blocks (heading / paragraph / list item / footnote / table).
 */
import { run, tidyRuns, runsText, dropChars, cleanWs, mode, median } from './util.js';
import { BULLET_RE, ORDERED_RE, NOTE_RE, endsParagraph, PAGE_NUM_RE, sectionNumber } from './patterns.js';
import { findTables } from './tables.js';

const half = ( n ) => Math.round( n * 2 ) / 2;

/** Items that overlap vertically by half their height share a line; that keeps superscripts on their line. */
export function clusterLines( items ) {
	const rows = [];
	for ( const it of [ ...items ].sort( ( a, b ) => a.base - b.base || a.x0 - b.x0 ) ) {
		const h = it.y1 - it.y0;
		const row = rows.slice( -5 ).reverse().find( ( r ) => Math.min( r.y1, it.y1 ) - Math.max( r.y0, it.y0 ) >= 0.5 * Math.min( h, r.y1 - r.y0 ) );
		if ( row ) {
			row.items.push( it );
			// The line box follows its main text only, so a raised note number cannot stretch it into the line above.
			if ( it.size >= 0.85 * row.size ) {
				row.y0 = Math.min( row.y0, it.y0 ); row.y1 = Math.max( row.y1, it.y1 ); row.size = Math.max( row.size, it.size );
			}
		} else {
			rows.push( { items: [ it ], y0: it.y0, y1: it.y1, size: it.size } );
		}
	}
	return rows;
}

/** One visual line: formatted runs plus the measurements later stages use as evidence. */
export function makeLine( items, page ) {
	const sorted = [ ...items ].sort( ( a, b ) => a.x0 - b.x0 );
	const vis = sorted.filter( ( i ) => i.text.trim() );
	if ( ! vis.length ) {
		return null;
	}
	const len = ( f ) => vis.reduce( ( s, i ) => s + ( f( i ) ? i.text.trim().length : 0 ), 0 );
	const total = len( () => true );
	const size = Number( mode( vis.map( ( i ) => ( { key: half( i.size ), n: i.text.trim().length } ) ), ( v ) => v.n ) );
	const base = median( vis.filter( ( i ) => half( i.size ) === size ).map( ( i ) => i.base ) );
	const runs = [];
	let prev = null;
	for ( const it of sorted ) {
		if ( ! it.text.trim() && ( ! prev || it.x0 < vis[ 0 ].x0 ) ) {
			continue;
		}
		const small = it.size <= 0.85 * size;
		const sup = small && it.base < base - 0.12 * size && it.text.trim() !== '';
		// PDF.js reports most spaces. A wide gap without one still separates words.
		if ( prev && ! /\s$/.test( prev.text ) && ! /^\s/.test( it.text ) && it.x0 - prev.x1 > 0.22 * size ) {
			runs.push( run( ' ' ) );
		}
		runs.push( run( it.text, { bold: it.bold, italic: it.italic, sup, href: it.href } ) );
		prev = it;
	}
	const x0 = vis[ 0 ].x0, x1 = Math.max( ...vis.map( ( i ) => i.x1 ) );
	const main = vis.filter( ( i ) => half( i.size ) === size );
	return {
		kind: 'line', page: page.page, runs: tidyRuns( runs ), size, base,
		x0, x1, y0: Math.min( ...main.map( ( i ) => i.y0 ) ), y1: Math.max( ...main.map( ( i ) => i.y1 ) ),
		bold: len( ( i ) => i.bold ) / total, italic: len( ( i ) => i.italic ) / total,
		tagHeading: len( ( i ) => i.tag?.heading ) / total >= 0.6, note: len( ( i ) => i.tag?.note ) / total >= 0.6,
		// Browsers and some office programs draw the bullet as a shape. Then only the tags say that a list item starts here.
		item: vis[ 0 ].tag?.item?.label && ! vis[ 0 ].tag.item.printed && ! vis[ 0 ].tag.cell ? vis[ 0 ].tag.item : null,
		artifact: vis.every( ( i ) => i.artifact ), shaded: shadedBehind( vis, page ),
		gap: vis.reduce( ( g, i, k ) => ( k ? Math.max( g, i.x0 - vis[ k - 1 ].x1 ) : 0 ), 0 ),
	};
}

/** A coloured bar drawn behind one line is how many government templates mark a section title. */
function shadedBehind( vis, page ) {
	const x0 = vis[ 0 ].x0, x1 = Math.max( ...vis.map( ( i ) => i.x1 ) );
	const y0 = Math.min( ...vis.map( ( i ) => i.y0 ) ), y1 = Math.max( ...vis.map( ( i ) => i.y1 ) );
	const cy = ( y0 + y1 ) / 2, h = y1 - y0;
	return page.shapes.some( ( s ) => s.filled && s.color && ! /^#f[a-f0-9]f[a-f0-9]f[a-f0-9]$/i.test( s.color )
		&& s.y0 < cy - 0.2 * h && s.y1 > cy + 0.2 * h && s.y1 - s.y0 < 3 * h && s.x0 <= x0 + 3 && s.x1 >= x1 - 3 && s.x1 - s.x0 > 0.4 * page.width );
}

/**
 * Multi-column pages. Look for a vertical gutter that stays empty over many consecutive rows with real text on both
 * sides; those rows are read as left column, then right column. Short labels beside values do not qualify.
 */
export function readingOrder( items, page, size ) {
	const rows = clusterLines( items.filter( ( i ) => i.text.trim() ) );
	const blank = items.filter( ( i ) => ! i.text.trim() );
	const gapsOf = ( r ) => {
		const s = [ ...r.items ].sort( ( a, b ) => a.x0 - b.x0 );
		const g = [ [ 0, s[ 0 ].x0 ] ];
		let right = s[ 0 ].x1;
		for ( const i of s.slice( 1 ) ) {
			if ( i.x0 - right > 1.1 * size ) {
				g.push( [ right, i.x0 ] );
			}
			right = Math.max( right, i.x1 );
		}
		g.push( [ right, page.width ] );
		return g;
	};
	const out = [];
	let columns = false;
	let k = 0;
	const plain = ( r ) => out.push( [ ...r.items ] );
	while ( k < rows.length ) {
		let best = null;
		for ( const seed of gapsOf( rows[ k ] ).slice( 1, -1 ) ) {
			let band = [ ...seed ], n = k;
			while ( n < rows.length ) {
				const hit = gapsOf( rows[ n ] ).map( ( g ) => [ Math.max( g[ 0 ], band[ 0 ] ), Math.min( g[ 1 ], band[ 1 ] ) ] ).find( ( g ) => g[ 1 ] - g[ 0 ] >= 1.1 * size );
				if ( ! hit ) {
					break;
				}
				band = hit;
				n++;
			}
			const mid = ( band[ 0 ] + band[ 1 ] ) / 2;
			const left = rows.slice( k, n ).map( ( r ) => r.items.filter( ( i ) => i.x1 <= mid ) ).filter( ( r ) => r.length );
			const right = rows.slice( k, n ).map( ( r ) => r.items.filter( ( i ) => i.x0 >= mid ) ).filter( ( r ) => r.length );
			const avg = ( side ) => side.reduce( ( s, r ) => s + r.reduce( ( a, i ) => a + i.text.length, 0 ), 0 ) / ( side.length || 1 );
			if ( left.length >= 5 && right.length >= 5 && avg( left ) >= 18 && avg( right ) >= 18 ) {
				best = { n, left, right };
				break;
			}
		}
		if ( best ) {
			columns = true;
			out.push( ...best.left, ...best.right );
			k = best.n;
		} else {
			plain( rows[ k++ ] );
		}
	}
	// Give white-space items back to the line they sit in, so word spacing survives.
	for ( const b of blank ) {
		const line = out.find( ( l ) => Math.abs( l[ 0 ].base - b.base ) < 0.5 * size && b.x0 >= Math.min( ...l.map( ( i ) => i.x0 ) ) && b.x1 <= Math.max( ...l.map( ( i ) => i.x1 ) ) + 1 );
		if ( line ) {
			line.push( b );
		}
	}
	return { lines: out.map( ( l ) => makeLine( l, page ) ).filter( Boolean ), columns };
}

const cellRuns = ( cell, page ) => {
	const runs = [];
	for ( const row of clusterLines( cell.items ) ) {
		const l = makeLine( row.items, page );
		if ( l ) {
			if ( runs.length ) {
				runs.push( run( ' ' ) );
			}
			runs.push( ...l.runs );
		}
	}
	return tidyRuns( runs );
};

/** Short rule in the lower part of the page: Word's footnote separator. */
function noteRule( seg, page ) {
	const c = seg.h.filter( ( s ) => s.y > 0.4 * page.height && s.x1 - s.x0 > 0.08 * page.width && s.x1 - s.x0 < 0.45 * page.width && s.x0 < 0.3 * page.width );
	return c.length ? Math.max( ...c.map( ( s ) => s.y ) ) : null;
}

/** Pages -> ordered lines, tables and pictures, with body-text size measured over the whole document. */
export function readLayout( pages, flags ) {
	const found = pages.map( findTables );
	const sizes = ( itemsOf ) => pages.flatMap( ( p, k ) => itemsOf( p, k ).filter( ( i ) => i.text.trim() && i.y0 > 0.08 * p.height && i.y1 < 0.92 * p.height ).map( ( i ) => ( { key: half( i.size ), n: i.text.length } ) ) );
	const outside = sizes( ( p, k ) => found[ k ].rest );
	// Small print in long tables would make ordinary paragraphs look large, so they only count when there is little else.
	const enough = outside.reduce( ( n, v ) => n + v.n, 0 ) >= 1500;
	const body = Number( mode( enough ? outside : sizes( ( p ) => p.items ), ( v ) => v.n ) ) || 10;
	const flow = [];
	for ( const [ k, p ] of pages.entries() ) {
		const { tables, rest, failed, seg } = found[ k ];
		if ( failed ) {
			flags.push( { code: 'table_not_reconstructed', severity: 'warning', page: p.page, message: 'The borders of a table on this page do not form a regular grid. Its text was kept as paragraphs. Compare it with the original PDF.' } );
		}
		const rotated = rest.filter( ( i ) => ! i.upright && i.text.trim() );
		const { lines, columns } = readingOrder( rest.filter( ( i ) => i.upright ), p, body );
		if ( rotated.length ) {
			flags.push( { code: 'rotated_text', severity: 'warning', page: p.page, message: 'Some text on this page is rotated. It was kept, but its position may be wrong.' } );
			lines.push( ...rotated.map( ( i ) => makeLine( [ i ], p ) ).filter( Boolean ) );
		}
		if ( columns ) {
			flags.push( { code: 'columns_detected', severity: 'info', page: p.page, message: 'This page has more than one column. The left column was read before the right one. Check the reading order.' } );
		}
		const rule = noteRule( seg, p );
		lines.forEach( ( l ) => {
			l.underRule = rule !== null && l.y0 > rule - 1;
			l.zone = l.y1 < 0.085 * p.height ? 'top' : l.y0 > 0.915 * p.height ? 'bottom' : null;
			l.pageHeight = p.height;
		} );
		for ( const t of tables ) {
			t.rows = t.rows.map( ( r ) => r.map( ( c ) => {
				const vis = c.items.filter( ( i ) => i.text.trim() );
				return { runs: cellRuns( c, p ), colspan: c.colspan, rowspan: c.rowspan, th: !! c.th, bold: vis.length > 0 && vis.every( ( i ) => i.bold ) };
			} ) );
		}
		// Tables and pictures go before the first line that starts below them (in the same column).
		const blocks = [ ...lines ];
		for ( const b of [ ...tables, ...p.pictures.filter( ( i ) => i.file ).map( ( i ) => ( { kind: 'image', page: p.page, ...i } ) ) ].sort( ( a, c ) => a.y0 - c.y0 ) ) {
			const at = blocks.findIndex( ( l ) => l.y0 >= b.y0 - 1 && l.x0 < b.x1 && l.x1 > b.x0 );
			blocks.splice( at < 0 ? blocks.length : at, 0, b );
		}
		flow.push( ...blocks );
	}
	return { flow, body };
}

/** Greek ordinal of a letter marker, used to test whether markers count upwards. */
const GREEK_ORDER = [ 'α', 'β', 'γ', 'δ', 'ε', 'στ', 'ζ', 'η', 'θ', 'ι', 'ια', 'ιβ' ];
const ROMANS = [ 'i', 'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x', 'xi', 'xii' ];
export function markerOf( text ) {
	let m = BULLET_RE.exec( text );
	if ( m ) {
		return { type: 'bullet', raw: m[ 1 ], length: m[ 0 ].length, options: [] };
	}
	m = ORDERED_RE.exec( text );
	if ( ! m ) {
		return null;
	}
	const v = m[ 2 ];
	const options = [];
	if ( /^\d+$/.test( v ) ) {
		options.push( [ '1', Number( v ) ] );
	}
	if ( ROMANS.includes( v ) ) {
		options.push( [ 'i', ROMANS.indexOf( v ) + 1 ] );
	}
	if ( /^[a-z]$/.test( v ) ) {
		options.push( [ 'a', v.charCodeAt( 0 ) - 96 ] );
	}
	if ( GREEK_ORDER.includes( v ) ) {
		options.push( [ 'α', GREEK_ORDER.indexOf( v ) + 1 ] );
	}
	return { type: 'ordered', raw: m[ 0 ].trim(), length: m[ 0 ].length, options };
}

/**
 * Group lines into text blocks. `headings` is the set of lines the heading stage accepted, so a paragraph can never
 * swallow a heading and a heading can span two lines.
 */
export function groupLines( flow, body, headings ) {
	const units = [];
	let cur = null;
	let prev = null;
	const close = () => {
		if ( cur ) {
			units.push( finish( cur ) );
			cur = null;
		}
	};
	const right = Math.max( 0, ...flow.filter( ( l ) => l.kind === 'line' && ! l.zone ).map( ( l ) => l.x1 ) );
	for ( const l of flow ) {
		if ( l.kind !== 'line' ) {
			close();
			prev = null;
			units.push( l );
			continue;
		}
		const text = runsText( l.runs );
		const drawn = l.item && ( ! prev || prev.item !== l.item );
		const marker = markerOf( text ) || ( drawn ? { type: 'bullet', raw: '', length: 0, options: [] } : null );
		const gap = prev && prev.page === l.page ? l.y0 - prev.y1 : Infinity;
		const head = headings.get( l );
		const isNote = ! head && ( l.note || ( l.underRule && l.size < 0.97 * body ) );
		const lastText = cur ? runsText( cur.lines[ cur.lines.length - 1 ].runs ) : '';
		const sameSize = cur && Math.abs( l.size - cur.size ) <= 0.6;
		const near = gap <= 1.05 * l.size && gap > -1.2 * l.size;
		const last = cur ? cur.lines[ cur.lines.length - 1 ] : null;
		const unfinished = cur && last.x1 > right - 5 * l.size && ! endsParagraph( lastText );
		let join = false;
		if ( cur && ! l.artifact && ! l.zone && ! cur.lines[ 0 ].zone && near ) {
			if ( head ) {
				join = cur.role === 'heading' && head.continues;
			} else if ( isNote ) {
				join = cur.role === 'footnote' && ! NOTE_RE.test( text );
			} else if ( marker && ! ( unfinished && /^([–—\-*·]|[^\d(].{0,2}\.)$/u.test( marker.raw ) && cur.role === 'paragraph' ) ) {
				// A dash or "ν." that opens a line in the middle of a sentence is part of the sentence, not a list marker.
				join = false;
			} else if ( l.item && cur.lines[ 0 ].item === l.item ) {
				join = sameSize;
			} else if ( cur.role === 'paragraph' ) {
				// A line that stopped well short of the right margin and ended a sentence closed its paragraph.
				const shortEnd = last.x1 < right - 6 * l.size && endsParagraph( lastText );
				const indented = l.x0 > cur.left + 1.2 * l.size && endsParagraph( lastText );
				// More space than between the paragraph's own lines, after a full stop, is paragraph spacing.
				const wider = cur.spacing !== null && gap > cur.spacing + 0.25 * l.size && endsParagraph( lastText );
				join = sameSize && ! shortEnd && ! indented && ! wider && ! sectionNumber( text )?.kind.startsWith( 'keyword' );
			} else if ( cur.role === 'list_item' ) {
				// Either a hanging indent, or an item whose text wraps back to the left margin.
				join = sameSize && ( l.x0 >= cur.markerX + 0.3 * l.size || unfinished );
			}
		}
		if ( join ) {
			cur.lines.push( l );
			cur.spacing = gap;
			cur.left = Math.min( cur.left, l.x0 );
			prev = l;
			continue;
		}
		close();
		cur = { role: head ? 'heading' : isNote ? 'footnote' : marker && ! l.zone && ! l.artifact ? 'list_item' : 'paragraph', lines: [ l ], size: l.size, left: l.x0, markerX: l.x0, marker, head, spacing: null };
		prev = l;
	}
	close();
	return units;

	function finish( c ) {
		const runs = [];
		let hyphen = false;
		c.lines.forEach( ( l, i ) => {
			if ( i ) {
				const before = runs[ runs.length - 1 ].text, after = l.runs[ 0 ].text;
				// The hyphen at a line end is always kept: only the author knows whether it belongs to the word.
				if ( /\p{L}-$/u.test( before ) && /^\p{Ll}/u.test( after ) ) {
					hyphen = true;
				} else {
					runs.push( run( ' ' ) );
				}
			}
			runs.push( ...l.runs.map( ( r ) => ( { ...r } ) ) );
		} );
		const a = c.lines[ 0 ], z = c.lines[ c.lines.length - 1 ];
		const u = {
			kind: 'text', role: c.role, page: a.page, endPage: z.page, runs: tidyRuns( runs ), size: c.size, x0: c.left, y0: a.y0, x1: Math.max( ...c.lines.map( ( l ) => l.x1 ) ), y1: z.y1,
			bold: a.bold, italic: a.italic, zone: a.zone, artifact: a.artifact, head: c.head, hyphen, pageHeight: a.pageHeight, lastX1: z.x1, fullWidth: z.x1 > right - 4 * c.size,
		};
		if ( c.role === 'list_item' ) {
			u.marker = c.marker;
			u.markerX = c.markerX;
			u.full = u.runs;
			u.runs = dropChars( u.runs, c.marker.length );
		}
		if ( c.role === 'footnote' ) {
			const m = NOTE_RE.exec( runsText( u.runs ) );
			u.noteId = m ? m[ 1 ] : null;
			u.full = u.runs;
			if ( m ) {
				u.runs = dropChars( u.runs, m[ 0 ].length );
			}
		}
		return u;
	}
}

export const isPageNumber = ( t ) => PAGE_NUM_RE.test( cleanWs( t ) );
