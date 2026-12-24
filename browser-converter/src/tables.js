/**
 * Stage 2a: tables. Three independent kinds of evidence, strongest first:
 *   1. tagged cells (the author's program recorded rows and cells),
 *   2. a drawn grid (horizontal and vertical rules that enclose cells),
 *   3. at least three stacked horizontal rules with text that starts at the same x positions in every row.
 * If none is conclusive the text stays ordinary text and a warning is raised. Cells are never invented.
 */
import { median } from './util.js';

const TOL = 2.5;

/** Reduce shapes to thin horizontal/vertical segments. A box contributes its four edges. */
export function segments( shapes, page ) {
	const h = [], v = [];
	for ( const s of shapes ) {
		const w = s.x1 - s.x0, t = s.y1 - s.y0;
		if ( w > 0.97 * page.width && t > 0.97 * page.height ) {
			continue; // page background
		}
		if ( s.color && /^#f[a-f0-9]f[a-f0-9]f[a-f0-9]$/i.test( s.color ) && ! s.stroked ) {
			continue; // white fill: invisible
		}
		if ( t <= 2 && w >= 4 ) {
			h.push( { y: ( s.y0 + s.y1 ) / 2, x0: s.x0, x1: s.x1 } );
		} else if ( w <= 2 && t >= 4 ) {
			v.push( { x: ( s.x0 + s.x1 ) / 2, y0: s.y0, y1: s.y1 } );
		} else if ( s.stroked && w >= 8 && t >= 8 ) {
			h.push( { y: s.y0, x0: s.x0, x1: s.x1 }, { y: s.y1, x0: s.x0, x1: s.x1 } );
			v.push( { x: s.x0, y0: s.y0, y1: s.y1 }, { x: s.x1, y0: s.y0, y1: s.y1 } );
		}
	}
	return { h: join( h, 'y', 'x0', 'x1' ), v: join( v, 'x', 'y0', 'y1' ) };
}

/** Join collinear pieces (dashes, and one border drawn cell by cell). */
function join( list, at, from, to ) {
	const out = [];
	for ( const s of [ ...list ].sort( ( a, b ) => a[ at ] - b[ at ] || a[ from ] - b[ from ] ) ) {
		const p = out.find( ( o ) => Math.abs( o[ at ] - s[ at ] ) <= 1.5 && s[ from ] <= o[ to ] + 5 && s[ to ] >= o[ from ] - 5 );
		if ( p ) {
			p[ from ] = Math.min( p[ from ], s[ from ] );
			p[ to ] = Math.max( p[ to ], s[ to ] );
		} else {
			out.push( { ...s } );
		}
	}
	return out;
}

const cluster = ( vals ) => {
	const out = [];
	for ( const v of [ ...vals ].sort( ( a, b ) => a - b ) ) {
		if ( ! out.length || v - out[ out.length - 1 ] > TOL ) {
			out.push( v );
		}
	}
	return out;
};

const centre = ( i ) => [ ( i.x0 + i.x1 ) / 2, ( i.y0 + i.y1 ) / 2 ];
const cellOf = ( items, extra = {} ) => ( { items, colspan: 1, rowspan: 1, ...extra } );

/** 1. Tagged tables. */
function tagged( items ) {
	const byId = new Map();
	for ( const it of items ) {
		if ( it.tag?.cell ) {
			const c = it.tag.cell;
			byId.set( c.table, [ ...( byId.get( c.table ) || [] ), it ] );
		}
	}
	const out = [];
	for ( const list of byId.values() ) {
		const rowIds = [ ...new Set( list.map( ( i ) => i.tag.cell.row ) ) ].sort( ( a, b ) => a - b );
		const cols = Math.max( ...list.map( ( i ) => i.tag.cell.col ) ) + 1;
		if ( cols < 2 || ! list.some( ( i ) => i.text.trim() ) ) {
			continue;
		}
		const rows = rowIds.map( ( r ) => Array.from( { length: cols }, ( _, c ) => {
			const own = list.filter( ( i ) => i.tag.cell.row === r && i.tag.cell.col === c );
			return cellOf( own, { th: own.some( ( i ) => i.tag.cell.th ) } );
		} ) );
		out.push( { rows, used: list, method: 'tagged' } );
	}
	return out;
}

/** 2. Drawn grids, including merged cells when the missing borders describe an exact rectangle. */
function ruled( items, seg ) {
	const groups = [];
	const touch = ( a, b ) => a.x0 <= b.x1 + TOL && b.x0 <= a.x1 + TOL && a.y0 <= b.y1 + TOL && b.y0 <= a.y1 + TOL;
	const all = [ ...seg.h.map( ( s ) => ( { x0: s.x0, x1: s.x1, y0: s.y, y1: s.y, h: s } ) ), ...seg.v.map( ( s ) => ( { x0: s.x, x1: s.x, y0: s.y0, y1: s.y1, v: s } ) ) ];
	for ( const s of all ) {
		const hit = groups.filter( ( g ) => g.some( ( o ) => ( !! o.h !== !! s.h ) && touch( o, s ) ) );
		const merged = [ s, ...hit.flat() ];
		hit.forEach( ( g ) => groups.splice( groups.indexOf( g ), 1 ) );
		groups.push( merged );
	}
	const out = [];
	for ( const g of groups ) {
		const hs = g.filter( ( s ) => s.h ).map( ( s ) => s.h ), vs = g.filter( ( s ) => s.v ).map( ( s ) => s.v );
		const xs = cluster( vs.map( ( s ) => s.x ) ), ys = cluster( hs.map( ( s ) => s.y ) );
		const R = ys.length - 1, C = xs.length - 1;
		if ( C < 2 || R < 1 || R * C > 20000 ) {
			continue; // one column is a frame around text, not a table
		}
		const wall = ( x, y0, y1 ) => vs.some( ( s ) => Math.abs( s.x - x ) <= TOL && s.y0 <= y0 + 3 && s.y1 >= y1 - 3 );
		const floor = ( y, x0, x1 ) => hs.some( ( s ) => Math.abs( s.y - y ) <= TOL && s.x0 <= x0 + 3 && s.x1 >= x1 - 3 );
		const owner = Array.from( { length: R }, ( _, r ) => Array.from( { length: C }, ( __, c ) => r * C + c ) );
		const relabel = ( a, b ) => owner.forEach( ( row ) => row.forEach( ( o, c ) => { if ( o === b ) { row[ c ] = a; } } ) );
		for ( let r = 0; r < R; r++ ) {
			for ( let c = 0; c < C; c++ ) {
				if ( c + 1 < C && ! wall( xs[ c + 1 ], ys[ r ], ys[ r + 1 ] ) && owner[ r ][ c ] !== owner[ r ][ c + 1 ] ) {
					relabel( owner[ r ][ c ], owner[ r ][ c + 1 ] );
				}
				if ( r + 1 < R && ! floor( ys[ r + 1 ], xs[ c ], xs[ c + 1 ] ) && owner[ r ][ c ] !== owner[ r + 1 ][ c ] ) {
					relabel( owner[ r ][ c ], owner[ r + 1 ][ c ] );
				}
			}
		}
		const used = items.filter( ( i ) => {
			const [ x, y ] = centre( i );
			return x >= xs[ 0 ] - 1 && x <= xs[ C ] + 1 && y >= ys[ 0 ] - 1 && y <= ys[ R ] + 1;
		} );
		if ( ! used.some( ( i ) => i.text.trim() ) ) {
			continue;
		}
		const at = ( i ) => {
			const [ x, y ] = centre( i );
			const c = Math.max( 0, xs.findIndex( ( v, k ) => k < C && x < xs[ k + 1 ] ) ), r = Math.max( 0, ys.findIndex( ( v, k ) => k < R && y < ys[ k + 1 ] ) );
			return owner[ r ][ x >= xs[ C ] ? C - 1 : c ];
		};
		const rows = [];
		let irregular = false;
		const done = new Set();
		for ( let r = 0; r < R; r++ ) {
			const row = [];
			for ( let c = 0; c < C; c++ ) {
				const o = owner[ r ][ c ];
				if ( done.has( o ) ) {
					continue;
				}
				done.add( o );
				let cs = 1, rs = 1;
				while ( c + cs < C && owner[ r ][ c + cs ] === o ) { cs++; }
				while ( r + rs < R && owner[ r + rs ][ c ] === o ) { rs++; }
				const area = owner.flat().filter( ( v ) => v === o ).length;
				if ( area !== cs * rs ) {
					irregular = true;
				}
				row.push( cellOf( used.filter( ( i ) => at( i ) === o ), { colspan: cs, rowspan: rs } ) );
			}
			rows.push( row );
		}
		const cells = rows.flat();
		if ( irregular || cells.length < 2 || rows.filter( ( r ) => r.length ).length < 1 ) {
			out.push( { failed: true, used } );
			continue;
		}
		out.push( { rows: rows.filter( ( r ) => r.length ), used, method: 'grid', merged: cells.some( ( c ) => c.colspan * c.rowspan > 1 ) } );
	}
	return out;
}

/** 3. Horizontal rules only: columns are accepted when the same start positions recur in every row. */
function ruleSeparated( items, seg, page ) {
	const out = [];
	const pool = seg.h.filter( ( s ) => s.x1 - s.x0 > 0.3 * page.width ).sort( ( a, b ) => a.y - b.y );
	while ( pool.length ) {
		const first = pool.shift();
		const stack = [ first ];
		for ( let k = 0; k < pool.length; ) {
			const s = pool[ k ];
			if ( Math.abs( s.x0 - first.x0 ) < 8 && Math.abs( s.x1 - first.x1 ) < 8 && s.y - stack[ stack.length - 1 ].y < 0.25 * page.height ) {
				stack.push( s );
				pool.splice( k, 1 );
			} else {
				k++;
			}
		}
		const visible = items.filter( ( i ) => i.text.trim() && i.x0 >= first.x0 - 6 && i.x1 <= first.x1 + 6 );
		const height = median( visible.map( ( i ) => i.y1 - i.y0 ) ) || 12;
		const ys = cluster( stack.map( ( s ) => s.y ) );
		// A header row often sits above the first rule. Take it only when it is directly above and has the same columns.
		const bands = [];
		for ( let k = 0; k + 1 < ys.length; k++ ) {
			bands.push( [ ys[ k ], ys[ k + 1 ] ] );
		}
		if ( bands.length < 2 ) {
			continue;
		}
		const inBand = ( b ) => visible.filter( ( i ) => { const y = centre( i )[ 1 ]; return y > b[ 0 ] && y < b[ 1 ]; } );
		const starts = ( list ) => {
			const s = [ ...list ].sort( ( a, b ) => a.x0 - b.x0 );
			const res = [];
			let right = -Infinity;
			for ( const i of s ) {
				if ( i.x0 - right > 1.1 * height ) {
					res.push( i.x0 );
				}
				right = Math.max( right, i.x1 );
			}
			return res;
		};
		const above = [ ys[ 0 ] - 2.6 * height, ys[ 0 ] ];
		const rowStarts = bands.map( ( b ) => starts( inBand( b ) ) );
		const cols = median( rowStarts.map( ( s ) => s.length ) );
		const model = rowStarts.find( ( s ) => s.length === cols );
		const fits = ( s ) => s.length === cols && s.every( ( x, k ) => Math.abs( x - model[ k ] ) <= 6 );
		if ( cols < 2 || cols > 12 || ! rowStarts.every( fits ) ) {
			continue;
		}
		if ( fits( starts( inBand( above ) ) ) ) {
			bands.unshift( above );
		}
		const columnOf = ( i ) => { let c = 0; model.forEach( ( x, k ) => { if ( i.x0 >= x - 6 ) { c = k; } } ); return c; };
		const used = [];
		const rows = bands.map( ( b ) => {
			const own = items.filter( ( i ) => { const y = centre( i )[ 1 ]; return y > b[ 0 ] && y < b[ 1 ] && i.x0 >= first.x0 - 6 && i.x1 <= first.x1 + 6; } );
			used.push( ...own );
			return model.map( ( _, c ) => cellOf( own.filter( ( i ) => columnOf( i ) === c ) ) );
		} );
		out.push( { rows, used, method: 'rules' } );
	}
	return out;
}

const boundsOf = ( list ) => ( { x0: Math.min( ...list.map( ( i ) => i.x0 ) ), y0: Math.min( ...list.map( ( i ) => i.y0 ) ), x1: Math.max( ...list.map( ( i ) => i.x1 ) ), y1: Math.max( ...list.map( ( i ) => i.y1 ) ) } );

/** @returns {{tables:Array, rest:Array, failed:number}} */
export function findTables( page ) {
	const seg = segments( page.shapes, page );
	const tables = [];
	let failed = 0;
	let rest = page.items;
	for ( const finder of [ ( i ) => tagged( i ), ( i ) => ruled( i, seg ), ( i ) => ruleSeparated( i, seg, page ) ] ) {
		for ( const t of finder( rest ) ) {
			if ( t.failed ) {
				failed++;
				continue;
			}
			const used = new Set( t.used );
			if ( t.used.some( ( i ) => ! rest.includes( i ) ) ) {
				continue;
			}
			rest = rest.filter( ( i ) => ! used.has( i ) );
			tables.push( { kind: 'table', page: page.page, rows: t.rows, method: t.method, ...boundsOf( t.used ), colX: columnsOf( t.rows ) } );
		}
	}
	return { tables, rest, failed, seg };
}

const columnsOf = ( rows ) => {
	const r = rows.find( ( x ) => x.every( ( c ) => c.items.length ) );
	return r ? r.map( ( c ) => Math.min( ...c.items.map( ( i ) => i.x0 ) ) ) : [];
};
