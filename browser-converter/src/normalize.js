/**
 * Stage 4: blocks -> the plugin's intermediate representation (IR 1.0), the same contract the Word reader and the
 * Python converter produce. Text that leaves the body (title, running headers, page numbers, the printed table of
 * contents) is listed in `metadata` or `removed`, so nothing disappears silently.
 */
import { cleanWs, runsText, run, tidyRuns, furnitureKey, fold, tokens, detectLanguage, SAFE_HREF } from './util.js';
import {
	VERSION_RE, VERSION_LINE_RE, DATE_LINE_RE, ISSUE_DATE_RE, IDENTIFIER_RE, AUTHORITY_RE, TOC_TITLE_RE, TOC_ENTRY_RE, TOC_LEADER_RE, CAPTION_RE, STATE_RE, OFFICE_RE, plainUpper, endsParagraph, sectionNumber,
} from './patterns.js';
import { readLayout, groupLines, isPageNumber } from './layout.js';
import { findHeadings, assignLevels } from './headings.js';

const textOf = ( u ) => cleanWs( runsText( u.full || u.runs ) );

/** Running headers/footers. Needs repetition or the author's own "artifact" mark, plus a position in the margin. */
export function stripFurniture( flow, pages, body, removed ) {
	const groups = new Map();
	for ( const l of flow ) {
		if ( l.kind !== 'line' ) {
			continue;
		}
		const margin = l.zone || ( l.artifact && ( l.y1 < 0.15 * l.pageHeight ? 'top' : l.y0 > 0.85 * l.pageHeight ? 'bottom' : null ) );
		if ( margin ) {
			const key = margin + '|' + furnitureKey( runsText( l.runs ) );
			groups.set( key, [ ...( groups.get( key ) || [] ), l ] );
		}
	}
	const drop = new Set();
	const furniture = [];
	for ( const [ key, list ] of groups ) {
		const where = key.split( '|' )[ 0 ];
		const pagesHit = new Set( list.map( ( l ) => l.page ) );
		const text = cleanWs( runsText( list[ 0 ].runs ) );
		const pageNumber = list.every( ( l ) => isPageNumber( runsText( l.runs ) ) );
		const repeated = pages.length > 1 && pagesHit.size >= Math.max( 2, Math.ceil( 0.4 * pages.length ) );
		const marked = list.every( ( l ) => l.artifact );
		const big = list[ 0 ].size >= 1.2 * body && ! marked;
		if ( ! pageNumber && ! marked && ( ! repeated || big || text.split( ' ' ).length > 25 ) ) {
			list.forEach( ( l ) => { l.zone = null; } ); // ordinary text that happens to sit near the edge
			continue;
		}
		list.forEach( ( l ) => drop.add( l ) );
		const kind = pageNumber ? 'page_number' : where === 'top' ? 'running_header' : 'running_footer';
		furniture.push( { kind, text } );
		removed.push( { kind, text, pages: [ ...pagesHit ], reason: marked ? 'Marked as a running header or footer in the PDF.' : 'Repeated in the page margin.' } );
	}
	return { flow: flow.filter( ( l ) => ! drop.has( l ) ), furniture };
}

/** The printed table of contents is replaced by the generated one. */
export function stripToc( units, removed, flags ) {
	const start = units.findIndex( ( u, i ) => u.kind === 'text' && ( ( TOC_TITLE_RE.test( textOf( u ) ) && units[ i + 1 ]?.kind === 'text' && TOC_ENTRY_RE.test( textOf( units[ i + 1 ] ) ) )
		|| ( TOC_LEADER_RE.test( textOf( u ) ) && units.slice( i, i + 3 ).every( ( n ) => n.kind === 'text' && TOC_ENTRY_RE.test( textOf( n ) ) ) && units.length > i + 2 ) ) );
	if ( start < 0 ) {
		return units;
	}
	let end = start + 1;
	const text = ( i, re ) => units[ i ]?.kind === 'text' && re.test( textOf( units[ i ] ) );
	for ( let more = true; more; ) {
		// An entry can run over several lines, and only the last of them has the dots and the page number.
		const wrapped = [ 1, 2 ].find( ( n ) => text( end + n, TOC_LEADER_RE ) && units[ end + n ].page === units[ end ].page && units.slice( end, end + n ).every( ( u ) => u.kind === 'text' ) );
		more = text( end, TOC_ENTRY_RE ) || !! wrapped;
		end += text( end, TOC_ENTRY_RE ) ? 1 : wrapped ? wrapped + 1 : 0;
	}
	const taken = units.slice( start, end );
	removed.push( { kind: 'source_toc', text: taken.map( textOf ).join( '\n' ), pages: [ ...new Set( taken.map( ( u ) => u.page ) ) ], reason: 'Replaced by the generated table of contents.' } );
	flags.push( { code: 'source_toc_replaced', severity: 'info', page: taken[ 0 ].page, message: 'The table of contents printed in the PDF was not copied. The page builds its own.' } );
	return [ ...units.slice( 0, start ), ...units.slice( end ) ];
}

/** Paragraphs and list items cut by a page break are joined when the sentence clearly continues. */
export function joinAcrossPages( units ) {
	const out = [];
	for ( const u of units ) {
		const p = [ ...out ].reverse().find( ( x ) => ! ( x.kind === 'text' && x.role === 'footnote' ) );
		if ( p && p.kind === 'text' && u.kind === 'text' && u.role === 'paragraph' && [ 'paragraph', 'list_item' ].includes( p.role ) && u.page === p.endPage + 1 && ! p.crossed
			&& Math.abs( p.size - u.size ) <= 0.6 && ! endsParagraph( runsText( p.runs ) ) && p.fullWidth && ( /^[\p{Ll}\d(«]/u.test( runsText( u.runs ) ) || p.role === 'paragraph' ) && ! sectionNumber( textOf( u ) )
			&& Math.abs( p.bold - u.bold ) < 0.5 ) {
			p.runs = tidyRuns( [ ...p.runs, run( ' ' ), ...u.runs ] );
			if ( p.full ) {
				p.full = tidyRuns( [ ...p.full, run( ' ' ), ...u.runs ] );
			}
			p.endPage = u.endPage;
			p.lastX1 = u.lastX1;
			p.fullWidth = u.fullWidth;
			p.y1 = u.y1;
			continue;
		}
		const q = out[ out.length - 1 ];
		if ( u.kind === 'table' && q?.kind === 'table' && u.page === ( q.endPage || q.page ) + 1 && u.colX.length >= 2 && u.colX.length === q.colX.length && u.colX.every( ( x, i ) => Math.abs( x - q.colX[ i ] ) < 8 ) && u.method === q.method ) {
			const same = ( a, b ) => a.map( ( c ) => cleanWs( runsText( c.runs ) ) ).join( '|' ) === b.map( ( c ) => cleanWs( runsText( c.runs ) ) ).join( '|' );
			q.rows.push( ...( same( u.rows[ 0 ], q.rows[ 0 ] ) ? u.rows.slice( 1 ) : u.rows ) );
			q.endPage = u.page;
			q.repeatedHeader = same( u.rows[ 0 ], q.rows[ 0 ] );
			continue;
		}
		out.push( u );
	}
	return out;
}

/** The letterhead on the first page stays in the text, but it is neither the title nor a section. */
export function markLetterhead( units ) {
	const first = units.filter( ( u ) => u.kind === 'text' && u.page === 1 );
	let i = first.findIndex( ( u ) => STATE_RE.test( plainUpper( textOf( u ) ) ) );
	if ( i < 0 ) {
		return;
	}
	do {
		first[ i ].role = 'paragraph';
		first[ i ].letterhead = true;
		i++;
	} while ( i < first.length && ( OFFICE_RE.test( plainUpper( textOf( first[ i ] ) ) ) || /(?:\sΚΑΙ|\sAND|,)$/u.test( plainUpper( textOf( first[ i - 1 ] ) ) ) ) ); // an office name can run over two lines
}

/** Where sections are numbered, a line in text size without a section number that stands directly on a table names the table. */
export function markTableLabels( units, body ) {
	if ( units.filter( ( u ) => u.role === 'heading' && u.head.number?.kind === 'decimal' ).length < 2 ) {
		return;
	}
	units.forEach( ( u, i ) => {
		if ( u.role === 'heading' && units[ i + 1 ]?.kind === 'table' && u.size < 1.12 * body && ( ! u.head.number || u.head.number.kind === 'letter' ) ) {
			u.role = 'paragraph';
		}
	} );
}

const meta = ( text, page, confidence, source ) => ( { text, page, confidence, source } );

/** Title, version, identifier, dates and authority. Only what the document states; otherwise null. */
export function readMetadata( units, furniture, info, flags ) {
	const md = { title: null, subtitle: null, description: null, version: null, date: null, identifier: null, authority: null, pdf: info };
	const drop = new Set();
	const first = units.filter( ( u ) => u.kind === 'text' && u.page === 1 && u.role !== 'footnote' );
	const at = first.findIndex( ( u ) => u.role === 'heading' && u.head.number && u.head.number.kind !== 'letter' );
	const front = ( at < 0 ? first : first.slice( 0, at ) );
	const furnitureText = new Set( furniture.map( ( f ) => fold( f.text ) ) );
	const candidates = front.filter( ( u ) => ! u.letterhead && ( u.role === 'heading' || u.size > 0 && u.bold >= 0.8 ) && textOf( u ).length <= 300 && ! VERSION_LINE_RE.test( textOf( u ) ) && ! DATE_LINE_RE.test( textOf( u ) ) );
	const best = Math.max( 0, ...candidates.map( ( u ) => u.size ) );
	const lead = candidates.findIndex( ( u ) => u.size >= best - 0.6 );
	if ( lead >= 0 ) {
		const parts = [ candidates[ lead ] ];
		// A title may be set on several lines of equal size directly below each other.
		for ( let i = front.indexOf( parts[ 0 ] ) + 1; i < front.length; i++ ) {
			const p = parts[ parts.length - 1 ], u = front[ i ];
			if ( candidates.includes( u ) && Math.abs( u.size - p.size ) <= 0.6 && u.y0 - p.y1 < 1.4 * u.size && ! u.head?.number ) {
				parts.push( u );
			} else {
				break;
			}
		}
		parts.forEach( ( u ) => drop.add( u ) );
		md.title = meta( parts.map( textOf ).join( ' ' ), 1, parts[ 0 ].role === 'heading' ? 0.9 : 0.6, 'page_text' );
		const next = front[ front.indexOf( parts[ parts.length - 1 ] ) + 1 ];
		if ( next && next.role === 'heading' && next.size < best - 0.6 && ! next.head.number ) {
			md.subtitle = meta( textOf( next ), 1, 0.7, 'page_text' );
			md.description = md.subtitle;
			drop.add( next );
		}
	} else if ( info.title.length > 3 && ! /\.(pdf|docx?|odt|indd)$/i.test( info.title ) && ! furnitureText.has( fold( info.title ) ) ) {
		// File properties are often left over from a template, so they are only a fallback and always flagged.
		md.title = meta( info.title, 1, 0.4, 'pdf_metadata' );
		flags.push( { code: 'title_from_metadata', severity: 'warning', page: 1, message: 'No title was found on the first page. The title in the file properties was used. Check it.' } );
	}
	for ( const u of front ) {
		const t = textOf( u );
		if ( drop.has( u ) || t.length > 200 ) {
			continue;
		}
		const v = VERSION_RE.exec( t ), d = ISSUE_DATE_RE.exec( t ), a = AUTHORITY_RE.exec( t );
		if ( v && ! md.version && t.length <= 80 ) {
			md.version = meta( v[ 2 ], 1, 0.95, 'page_text' );
		}
		if ( ( d || DATE_LINE_RE.test( t ) ) && ! md.date && t.length <= 80 ) {
			md.date = meta( d ? d[ 2 ] : t, 1, d ? 0.95 : 0.7, 'page_text' );
		}
		if ( a && ! md.authority ) {
			md.authority = meta( cleanWs( a[ 1 ] ), 1, 0.9, 'page_text' );
		}
		if ( VERSION_LINE_RE.test( t ) || DATE_LINE_RE.test( t ) || ( d && cleanWs( d[ 0 ] ) === t ) ) {
			drop.add( u ); // shown in the document details instead
		}
	}
	for ( const f of furniture ) {
		const v = VERSION_RE.exec( f.text ), i = IDENTIFIER_RE.exec( f.text ), d = ISSUE_DATE_RE.exec( f.text );
		if ( v && ! md.version ) {
			md.version = meta( v[ 2 ], 1, 0.9, 'running_text' );
		}
		if ( i && ! md.identifier ) {
			md.identifier = meta( i[ 2 ], 1, 0.9, 'running_text' );
		}
		if ( d && ! md.date ) {
			md.date = meta( d[ 2 ], 1, 0.8, 'running_text' );
		}
	}
	if ( ! md.identifier ) {
		const source = [ md.title?.text, ...front.filter( ( u ) => textOf( u ).length <= 80 ).map( textOf ) ].filter( Boolean ).map( ( t ) => IDENTIFIER_RE.exec( t ) ).find( Boolean );
		if ( source ) {
			md.identifier = meta( source[ 2 ], 1, 0.8, 'page_text' );
		}
	}
	return { md, drop };
}

function attachCaptions( units ) {
	const used = new Set();
	units.forEach( ( u, i ) => {
		if ( u.kind !== 'table' && u.kind !== 'image' ) {
			return;
		}
		for ( const j of [ i - 1, i + 1 ] ) {
			const c = units[ j ];
			if ( c?.kind === 'text' && ! used.has( c ) && c.page === u.page && c.role !== 'heading' && CAPTION_RE.test( textOf( c ) ) && textOf( c ).length <= 250 && Math.min( Math.abs( u.y0 - c.y1 ), Math.abs( c.y0 - u.y1 ) ) < 48 ) {
				u.caption = c.runs;
				used.add( c );
				return;
			}
		}
	} );
	return units.filter( ( u ) => ! used.has( u ) );
}

/**
 * Consecutive list items -> one list. An ordered list is only used when the markers really count up, because the
 * browser renumbers it. Greek letters (α, β, γ) have no HTML list type, so those stay as text with their own marker.
 */
export function buildLists( units ) {
	const out = [];
	const literal = ( u ) => ( { ...u, role: 'paragraph', runs: u.full } );
	for ( let i = 0; i < units.length; ) {
		if ( units[ i ].role !== 'list_item' ) {
			out.push( units[ i++ ] );
			continue;
		}
		let group = [];
		while ( i < units.length && units[ i ].role === 'list_item' ) {
			group.push( units[ i++ ] );
		}
		while ( group.length ) {
			const base = group[ 0 ];
			const n = group.findIndex( ( u, k ) => k > 0 && u.marker.type !== base.marker.type && u.markerX < base.markerX + 0.8 * base.size );
			const part = n < 0 ? group : group.slice( 0, n );
			group = n < 0 ? [] : group.slice( n );
			out.push( ...listFrom( part, literal ) );
		}
	}
	return out;
}

function listFrom( items, literal ) {
	const nest = ( list ) => {
		// Items further right than the first are children of the item before them.
		const base = list[ 0 ].markerX, step = 0.8 * list[ 0 ].size;
		const nodes = [];
		for ( const u of list ) {
			const last = nodes[ nodes.length - 1 ];
			// Compare positions only on one page: inner and outer pages of a book have different margins.
			if ( last && u.markerX > base + step ) {
				last.below.push( u );
			} else {
				nodes.push( { u, below: [] } );
			}
		}
		return nodes;
	};
	const kindOf = ( nodes ) => {
		if ( nodes[ 0 ].u.marker.type === 'bullet' ) {
			return nodes.every( ( n ) => n.u.marker.type === 'bullet' ) ? { ordered: false, type: '1', start: 1 } : null;
		}
		for ( const [ type, start ] of nodes[ 0 ].u.marker.options ) {
			if ( type !== 'α' && nodes.every( ( n, k ) => n.u.marker.options.some( ( o ) => o[ 0 ] === type && o[ 1 ] === start + k ) ) ) {
				return { ordered: true, type, start };
			}
		}
		return null;
	};
	const build = ( list ) => {
		const nodes = nest( list );
		const kind = kindOf( nodes );
		if ( ! kind ) {
			return null;
		}
		const children = nodes.map( ( n ) => ( n.below.length ? build( n.below ) : null ) );
		// One nested list type per level is all the IR can carry; anything else keeps its printed markers.
		if ( nodes.some( ( n, k ) => n.below.length && ( ! children[ k ] || children[ k ].ordered !== kind.ordered || kind.ordered && ( children[ k ].type !== kind.type || children[ k ].start !== 1 ) ) ) ) {
			return null;
		}
		return { ...kind, items: nodes.map( ( n, k ) => ( { runs: n.u.runs, children: children[ k ] ? children[ k ].items : [], page: n.u.page } ) ) };
	};
	const whole = build( items );
	if ( whole ) {
		return [ { kind: 'list', page: items[ 0 ].page, ...whole } ];
	}
	const out = [];
	for ( const n of nest( items ) ) {
		const prev = out[ out.length - 1 ];
		if ( n.u.marker.type === 'bullet' ) {
			const child = n.below.length ? build( n.below ) : null;
			const plain = n.below.length && ( ! child || child.ordered );
			const node = { runs: n.u.runs, children: child && ! plain ? child.items : [], page: n.u.page };
			if ( prev?.kind === 'list' && ! prev.ordered && ! prev.closed ) {
				prev.items.push( node );
			} else {
				out.push( { kind: 'list', page: n.u.page, ordered: false, type: '1', start: 1, items: [ node ] } );
			}
			if ( plain ) {
				out[ out.length - 1 ].closed = true;
				out.push( ...( child ? [ { kind: 'list', page: n.below[ 0 ].page, ...child } ] : n.below.map( literal ) ) );
			}
		} else {
			out.push( literal( n.u ) );
			if ( n.below.length ) {
				const child = build( n.below );
				out.push( ...( child ? [ { kind: 'list', page: n.below[ 0 ].page, ...child } ] : n.below.map( literal ) ) );
			}
		}
	}
	return out;
}

function linkNotes( units, notes, flags ) {
	const byPage = new Map( notes.map( ( n ) => [ n.page + '|' + n.noteId, n ] ) );
	const visit = ( runs, u ) => ( runs || [] ).forEach( ( r ) => {
		const n = r.sup && ( byPage.get( u.page + '|' + r.text.trim() ) || byPage.get( ( u.endPage || u.page ) + '|' + r.text.trim() ) );
		if ( n ) {
			r.fnref = n.id;
			n.linked = true;
		}
	} );
	const items = ( list, u ) => list.forEach( ( it ) => {
		visit( it.runs, { page: it.page } );
		items( it.children, u );
	} );
	for ( const u of units ) {
		visit( u.runs, u );
		if ( u.items ) {
			items( u.items, u );
		}
		( u.rows || [] ).forEach( ( r ) => r.forEach( ( c ) => visit( c.runs, u ) ) );
	}
	notes.filter( ( n ) => ! n.linked ).forEach( ( n ) => flags.push( { code: 'footnote_unreferenced', severity: 'warning', page: n.page, detail: n.noteId || '?', message: `No marker was found in the text for footnote "${ n.noteId || '?' }".` } ) );
}

const cleanRuns = ( runs ) => ( runs || [] ).map( ( r ) => {
	const o = { text: r.text, bold: !! r.bold, italic: !! r.italic, sup: !! r.sup, href: r.href && SAFE_HREF.test( r.href ) ? r.href : null };
	if ( r.fnref ) {
		o.fnref = r.fnref;
	}
	return o;
} );

/** @returns the IR object (without the source checksum, which the caller adds) */
export function normalize( raw, version ) {
	const flags = [], removed = [];
	const sourceText = raw.pages.flatMap( ( p ) => p.items.map( ( i ) => i.text ) ).join( ' ' );
	const { flow: all, body } = readLayout( raw.pages, flags );
	const { flow, furniture } = stripFurniture( all, raw.pages, body, removed );
	let units = groupLines( flow, body, findHeadings( flow, body, raw.outline ) );
	units = joinAcrossPages( stripToc( units, removed, flags ) );
	markLetterhead( units );
	const { md, drop } = readMetadata( units, furniture, raw.info, flags );
	for ( const u of drop ) {
		if ( ! [ md.title?.text, md.subtitle?.text ].some( ( t ) => t && t.includes( textOf( u ) ) ) ) {
			removed.push( { kind: 'front_matter', text: textOf( u ), pages: [ u.page ], reason: 'Shown in the document details.' } );
		}
	}
	units = units.filter( ( u ) => ! drop.has( u ) );
	markTableLabels( units, body );
	const heads = units.filter( ( u ) => u.role === 'heading' );
	assignLevels( heads, flags );
	const notes = units.filter( ( u ) => u.role === 'footnote' );
	notes.forEach( ( n, i ) => { n.id = 'n' + String( i + 1 ).padStart( 4, '0' ); } );
	units = buildLists( attachCaptions( units.filter( ( u ) => u.role !== 'footnote' ) ) );
	linkNotes( units, notes, flags );
	if ( units.some( ( u ) => u.hyphen ) ) {
		flags.push( { code: 'hyphenation_joined', severity: 'info', page: units.find( ( u ) => u.hyphen ).page, message: 'A hyphen at the end of a line was kept. Check for a word that was split by the layout.' } );
	}
	if ( raw.skippedImages ) {
		flags.push( { code: 'images_not_copied', severity: 'warning', page: 1, detail: String( raw.skippedImages ), message: `${ raw.skippedImages } picture(s) could not be copied. Add them from the original PDF if they matter.` } );
	}
	let id = 0;
	const blocks = units.map( ( u ) => {
		const b = { id: 'b' + String( ++id ).padStart( 4, '0' ), page: u.page };
		if ( u.kind === 'list' ) {
			const map = ( l ) => l.map( ( it ) => ( { runs: cleanRuns( it.runs ), children: map( it.children ) } ) );
			return { ...b, type: 'list', ordered: u.ordered, list_type: u.type, start: u.start, items: map( u.items ), confidence: 0.85 };
		}
		if ( u.kind === 'table' ) {
			const head = u.rows[ 0 ].every( ( c ) => c.th || c.bold || ! c.runs.length ) && u.rows[ 0 ].some( ( c ) => c.runs.length );
			if ( ! head ) {
				flags.push( { code: 'table_header_unknown', severity: 'warning', page: u.page, message: 'No header row was recognised in a table on this page. Set one in the editor if the first row contains column titles.' } );
			}
			return { ...b, type: 'table', header_rows: head && u.rows.length > 1 ? 1 : 0, caption: u.caption ? cleanRuns( u.caption ) : null, confidence: 0.85,
				rows: u.rows.map( ( r ) => r.map( ( c ) => ( { runs: cleanRuns( c.runs ), colspan: c.colspan, rowspan: c.rowspan } ) ) ) };
		}
		if ( u.kind === 'image' ) {
			flags.push( { code: 'image_alt_missing', severity: 'warning', page: u.page, message: 'A picture has no text alternative. Describe it before publishing.' } );
			return { ...b, type: 'image', file: u.file, alt: null, caption: u.caption ? cleanRuns( u.caption ) : null, confidence: 0.9 };
		}
		if ( u.role === 'heading' ) {
			return { ...b, type: 'heading', level: u.level, number: u.number, runs: cleanRuns( u.runs ), confidence: Number( u.confidence.toFixed( 2 ) ), evidence: u.head.reasons.slice( 0, 12 ) };
		}
		return { ...b, type: 'paragraph', runs: cleanRuns( u.runs ), confidence: 0.9 };
	} );
	notes.forEach( ( n ) => blocks.push( { id: n.id, page: n.page, type: 'footnote', marker: n.noteId, runs: cleanRuns( n.runs ), confidence: 0.8 } ) );
	if ( ! heads.length ) {
		flags.push( { code: 'no_headings_found', severity: 'warning', page: 1, message: 'No headings were found, so the table of contents will be empty.' } );
	}
	const { lang, mixed } = detectLanguage( sourceText );
	const count = ( t ) => blocks.filter( ( b ) => b.type === t ).length;
	return {
		schema_version: '1.0',
		generator: { engine: 'browser-pdfjs', name: 'tdp-browser-converter', version },
		source: { kind: 'pdf', language: lang, mixed_language: mixed, pages: raw.pages.length, tagged: raw.tagged },
		metadata: md, blocks, removed, flags,
		verification: verify( sourceText, blocks, md, removed, flags, raw.pages ),
		summary: { pages: raw.pages.length, headings: count( 'heading' ), paragraphs: count( 'paragraph' ), lists: count( 'list' ), tables: count( 'table' ), images: count( 'image' ), footnotes: count( 'footnote' ) },
	};
}

/** All text of the IR, in order. Exported because the evaluation script uses the same reading. */
export function irText( blocks ) {
	const out = [];
	const items = ( l ) => l.forEach( ( i ) => { out.push( runsText( i.runs ) ); items( i.children ); } );
	for ( const b of blocks ) {
		if ( b.type === 'footnote' && b.marker ) {
			out.push( b.marker );
		}
		if ( b.runs ) {
			out.push( runsText( b.runs ) );
		}
		if ( b.items ) {
			items( b.items );
		}
		( b.rows || [] ).forEach( ( r ) => r.forEach( ( c ) => out.push( runsText( c.runs ) ) ) );
		if ( b.caption ) {
			out.push( runsText( b.caption ) );
		}
	}
	return out.join( '\n' );
}

/** Compare every letter and digit PDF.js delivered with what is in the draft or in `removed`. Loss must be visible. */
function verify( sourceText, blocks, md, removed, flags, pages ) {
	const bag = ( s ) => {
		const m = new Map();
		for ( const c of tokens( s ).join( '' ) ) {
			m.set( c, ( m.get( c ) || 0 ) + 1 );
		}
		return m;
	};
	const src = bag( sourceText );
	// A removed running line stands for all its copies, so its text counts once per page it appeared on.
	const out = bag( [ irText( blocks ), md.title?.source === 'page_text' ? md.title.text : '', md.subtitle?.text || '', ...removed.flatMap( ( r ) => r.pages.map( () => r.text ) ) ].join( '\n' ) );
	let total = 0, kept = 0;
	for ( const [ c, n ] of src ) {
		total += n;
		kept += Math.min( n, out.get( c ) || 0 );
	}
	const coverage = total ? kept / total : 0;
	if ( coverage < 0.995 ) {
		flags.push( { code: 'partial_text', severity: 'error', page: 1, detail: `${ ( coverage * 100 ).toFixed( 1 ) }%`, message: `Only ${ ( coverage * 100 ).toFixed( 1 ) }% of the text in the PDF could be placed in the draft. Compare it with the original before publishing.` } );
	}
	return { method: 'pdfjs-characters', coverage: Number( coverage.toFixed( 5 ) ), characters: total, pages: pages.length };
}
