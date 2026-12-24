/**
 * Stage 1: PDF.js -> plain page descriptions.
 *
 * A PDF does not contain paragraphs or headings. It contains instructions such as "draw these glyphs at x,y" and "fill
 * this rectangle". This stage collects them in one coordinate system (origin top-left, y downwards, rotation applied);
 * the later stages infer the structure. Output is plain data, so those stages need no PDF.js and are easy to test.
 */
import { ConversionError, cleanText, fixGreekMu, SAFE_HREF } from './util.js';

const multiply = ( a, b ) => [
	a[ 0 ] * b[ 0 ] + a[ 2 ] * b[ 1 ], a[ 1 ] * b[ 0 ] + a[ 3 ] * b[ 1 ],
	a[ 0 ] * b[ 2 ] + a[ 2 ] * b[ 3 ], a[ 1 ] * b[ 2 ] + a[ 3 ] * b[ 3 ],
	a[ 0 ] * b[ 4 ] + a[ 2 ] * b[ 5 ] + a[ 4 ], a[ 1 ] * b[ 4 ] + a[ 3 ] * b[ 5 ] + a[ 5 ],
];
const point = ( m, x, y ) => [ m[ 0 ] * x + m[ 2 ] * y + m[ 4 ], m[ 1 ] * x + m[ 3 ] * y + m[ 5 ] ];

function boxOf( m, xs, ys ) {
	const p = xs.map( ( x, i ) => point( m, x, ys[ i ] ) );
	return {
		x0: Math.min( ...p.map( ( q ) => q[ 0 ] ) ), y0: Math.min( ...p.map( ( q ) => q[ 1 ] ) ),
		x1: Math.max( ...p.map( ( q ) => q[ 0 ] ) ), y1: Math.max( ...p.map( ( q ) => q[ 1 ] ) ),
	};
}

/** Filled rectangles, ruled lines and image placements, in viewport coordinates. */
export function readGraphics( ops, OPS, base ) {
	const shapes = [];
	const images = [];
	const stack = [];
	let ctm = base;
	let fill = '#000000';
	const FILL = new Set( [ OPS.fill, OPS.eoFill, OPS.fillStroke, OPS.eoFillStroke, OPS.closeFillStroke, OPS.closeEOFillStroke ] );
	const STROKE = new Set( [ OPS.stroke, OPS.closeStroke, OPS.fillStroke, OPS.eoFillStroke, OPS.closeFillStroke, OPS.closeEOFillStroke ] );
	for ( let i = 0; i < ops.fnArray.length; i++ ) {
		const fn = ops.fnArray[ i ];
		const a = ops.argsArray[ i ];
		if ( fn === OPS.save ) {
			stack.push( [ ctm, fill ] );
		} else if ( fn === OPS.restore ) {
			if ( stack.length ) {
				[ ctm, fill ] = stack.pop();
			}
		} else if ( fn === OPS.transform ) {
			ctm = multiply( ctm, a );
		} else if ( fn === OPS.paintFormXObjectBegin ) {
			stack.push( [ ctm, fill ] );
			if ( a[ 0 ] ) {
				ctm = multiply( ctm, a[ 0 ] );
			}
		} else if ( fn === OPS.paintFormXObjectEnd ) {
			if ( stack.length ) {
				[ ctm, fill ] = stack.pop();
			}
		} else if ( fn === OPS.setFillRGBColor ) {
			fill = String( a[ 0 ] );
		} else if ( fn === OPS.constructPath ) {
			const filled = FILL.has( a[ 0 ] );
			const stroked = STROKE.has( a[ 0 ] );
			const data = a[ 1 ]?.[ 0 ];
			if ( ( ! filled && ! stroked ) || ! data?.length ) {
				continue;
			}
			let xs = [], ys = [], curved = false;
			const flush = () => {
				if ( xs.length > 1 && ! curved ) {
					shapes.push( { ...boxOf( ctm, xs, ys ), color: filled ? fill : null, filled, stroked } );
				}
				xs = []; ys = []; curved = false;
			};
			for ( let k = 0; k < data.length; ) {
				const op = data[ k++ ]; // 0 move, 1 line, 2 cubic, 3 quadratic, 4 close
				if ( op === 0 ) {
					flush();
				}
				if ( op <= 1 ) {
					xs.push( data[ k ] ); ys.push( data[ k + 1 ] ); k += 2;
				} else if ( op === 2 ) {
					curved = true; k += 6;
				} else if ( op === 3 ) {
					curved = true; k += 4;
				} else if ( op !== 4 ) {
					break; // unknown opcode: keep what is certain, never guess
				}
			}
			flush();
		} else if ( fn === OPS.paintImageXObject || fn === OPS.paintInlineImageXObject || fn === OPS.paintImageMaskXObject ) {
			images.push( boxOf( ctm, [ 0, 1, 0, 1 ], [ 0, 0, 1, 1 ] ) );
		}
	}
	return { shapes, images };
}

/** marked-content id -> structure role ("H", "TD", "Note"…) plus table coordinates, from the tagged-PDF tree. */
export function readTags( tree ) {
	const map = new Map();
	let table = 0;
	const walk = ( node, ctx ) => {
		if ( node.type === 'content' ) {
			map.set( node.id, ctx );
			return;
		}
		const role = node.role || '';
		let next = ctx;
		if ( /^(H\d?|Title)$/.test( role ) ) {
			next = { ...ctx, heading: role };
		} else if ( role === 'Table' && ! ctx.table ) {
			next = { ...ctx, table: { id: ++table, row: -1, col: -1 } };
		} else if ( role === 'TR' && ctx.table ) {
			ctx.table.row++;
			ctx.table.col = -1;
		} else if ( ( role === 'TD' || role === 'TH' ) && ctx.table ) {
			ctx.table.col++;
			next = { ...ctx, cell: { table: ctx.table.id, row: ctx.table.row, col: ctx.table.col, th: role === 'TH' } };
		} else if ( role === 'Note' ) {
			next = { ...ctx, note: true };
		} else if ( role === 'LI' ) {
			next = { ...ctx, item: { label: false, printed: false }, inLabel: false };
		} else if ( role === 'Lbl' && ctx.item ) {
			ctx.item.label = true;
			next = { ...ctx, inLabel: true };
		}
		( node.children || [] ).forEach( ( c ) => walk( c, next ) );
	};
	if ( tree ) {
		walk( tree, {} );
	}
	return map;
}

const BOLD = /bold|black|heavy|demi|semibd/i;
const ITALIC = /italic|oblique/i;

function readItems( content, page, base, tags, links ) {
	const items = [];
	const stack = [];
	let rotated = 0;
	for ( const it of content.items ) {
		if ( it.type ) {
			if ( it.type.startsWith( 'begin' ) ) {
				stack.push( { id: it.id || null, tag: it.tag } );
			} else if ( it.type === 'endMarkedContent' ) {
				stack.pop();
			}
			continue;
		}
		const text = fixGreekMu( cleanText( it.str ) );
		if ( ! text ) {
			continue;
		}
		const m = multiply( base, it.transform );
		const size = Math.hypot( m[ 2 ], m[ 3 ] ) || Math.hypot( m[ 0 ], m[ 1 ] );
		if ( ! ( size > 0.5 ) || ! text.trim() && ! it.width ) {
			continue;
		}
		const upright = Math.abs( m[ 1 ] ) < 0.2 * Math.abs( m[ 0 ] ) && m[ 0 ] > 0;
		if ( ! upright && text.trim() ) {
			rotated++;
		}
		let name;
		try {
			name = page.commonObjs.get( it.fontName )?.name || '';
		} catch {
			name = ''; // the font was not needed for drawing; weight is then unknown, not assumed
		}
		const owner = [ ...stack ].reverse().find( ( s ) => s.id && tags.has( s.id ) );
		const tag = owner ? tags.get( owner.id ) : null;
		if ( tag?.inLabel && text.trim() ) {
			tag.item.printed = true; // the bullet or number is text, so the text itself shows where the item starts
		}
		const w = it.width;
		const x0 = m[ 4 ], y = m[ 5 ];
		const box = upright
			? { x0, x1: x0 + w, y0: y - 0.8 * size, y1: y + 0.2 * size }
			: { x0: Math.min( x0, x0 + ( m[ 0 ] / size ) * w ), x1: Math.max( x0 + 0.2 * size, x0 + ( m[ 0 ] / size ) * w ), y0: Math.min( y, y + ( m[ 1 ] / size ) * w ), y1: Math.max( y, y + ( m[ 1 ] / size ) * w ) };
		const cx = ( box.x0 + box.x1 ) / 2, cy = ( box.y0 + box.y1 ) / 2;
		const link = links.find( ( l ) => cx >= l.x0 - 1 && cx <= l.x1 + 1 && cy >= l.y0 - 2 && cy <= l.y1 + 2 );
		items.push( {
			text, ...box, base: y, size, upright,
			bold: BOLD.test( name ), italic: ITALIC.test( name ),
			href: link ? link.url : null,
			artifact: stack.some( ( s ) => s.tag === 'Artifact' ),
			tag,
		} );
	}
	return { items, rotated };
}

function readLinks( annotations, base ) {
	return annotations
		.filter( ( a ) => a.subtype === 'Link' && SAFE_HREF.test( a.url || a.unsafeUrl || '' ) )
		.map( ( a ) => ( { url: a.url || a.unsafeUrl, ...boxOf( base, [ a.rect[ 0 ], a.rect[ 2 ] ], [ a.rect[ 1 ], a.rect[ 3 ] ] ) } ) );
}

/** Glue touching image pieces together: Word stores one picture as many strips. */
export function mergeBoxes( boxes, gap = 2 ) {
	const out = boxes.map( ( b ) => ( { ...b } ) );
	for ( let changed = true; changed; ) {
		changed = false;
		for ( let i = 0; i < out.length && ! changed; i++ ) {
			for ( let j = i + 1; j < out.length; j++ ) {
				const a = out[ i ], b = out[ j ];
				if ( a.x0 <= b.x1 + gap && b.x0 <= a.x1 + gap && a.y0 <= b.y1 + gap && b.y0 <= a.y1 + gap ) {
					out[ i ] = { x0: Math.min( a.x0, b.x0 ), y0: Math.min( a.y0, b.y0 ), x1: Math.max( a.x1, b.x1 ), y1: Math.max( a.y1, b.y1 ) };
					out.splice( j, 1 );
					changed = true;
					break;
				}
			}
		}
	}
	return out;
}

/** Follow each bookmark to its page so it can support (never replace) heading detection. */
async function readOutline( doc ) {
	const out = [];
	const walk = async ( nodes, level ) => {
		for ( const n of nodes || [] ) {
			if ( out.length >= 2000 ) {
				return;
			}
			let page;
			try {
				const dest = typeof n.dest === 'string' ? await doc.getDestination( n.dest ) : n.dest;
				page = dest?.[ 0 ] && typeof dest[ 0 ] === 'object' ? ( await doc.getPageIndex( dest[ 0 ] ) ) + 1 : null;
			} catch {
				page = null; // a broken bookmark target is common and harmless
			}
			out.push( { title: cleanText( n.title ), level, page } );
			await walk( n.items, level + 1 );
		}
	};
	await walk( await doc.getOutline(), 1 );
	return out;
}

const pdfDate = ( s ) => {
	const m = /^D:(\d{4})(\d{2})(\d{2})/.exec( s || '' );
	return m ? `${ m[ 1 ] }-${ m[ 2 ] }-${ m[ 3 ] }` : null;
};

/** Errors PDF.js can raise when opening, mapped to our stable codes. */
export function openErrorCode( e ) {
	if ( e?.name === 'PasswordException' ) {
		return 'PASSWORD';
	}
	if ( e?.name === 'InvalidPDFException' || e?.name === 'FormatError' || /Invalid PDF|zero bytes/i.test( e?.message || '' ) ) {
		return 'CORRUPT_PDF';
	}
	return 'READ_FAILED';
}

/**
 * @param {Object}     pdfjs   the PDF.js library
 * @param {Uint8Array} data    file bytes (PDF.js takes ownership of the buffer)
 * @param {Object}     options PDF.js resource settings
 * @param {Object}     limits  {pages, chars, images, millis}
 * @param {Function}   progress called with (done, total)
 * @param {Function|null} renderer async (page, box) => image file | null
 */
export async function extract( pdfjs, data, options, limits, progress = () => {}, renderer = null ) {
	const started = Date.now();
	const task = pdfjs.getDocument( {
		...options, data, verbosity: 0, enableXfa: false, disableFontFace: true, isEvalSupported: false,
		fontExtraProperties: true, maxImageSize: 40e6, stopAtErrors: false,
	} );
	let doc;
	try {
		doc = await task.promise;
	} catch ( e ) {
		await task.destroy().catch( () => {} );
		throw new ConversionError( openErrorCode( e ), e?.name );
	}
	try {
		if ( doc.numPages > limits.pages ) {
			throw new ConversionError( 'TOO_MANY_PAGES' );
		}
		const { OPS } = pdfjs;
		const meta = await doc.getMetadata().catch( () => ( { info: {} } ) );
		const pages = [];
		let chars = 0, imageCount = 0, skipped = 0;
		for ( let n = 1; n <= doc.numPages; n++ ) {
			if ( Date.now() - started > limits.millis ) {
				throw new ConversionError( 'TIMEOUT' );
			}
			let page;
			try {
				page = await doc.getPage( n );
			} catch ( e ) {
				throw new ConversionError( 'CORRUPT_PDF', e?.name );
			}
			const view = page.getViewport( { scale: 1 } );
			const base = view.transform;
			const [ ops, annotations, tree ] = await Promise.all( [ page.getOperatorList(), page.getAnnotations().catch( () => [] ), page.getStructTree().catch( () => null ) ] );
			const content = await page.getTextContent( { includeMarkedContent: true } );
			const { shapes, images } = readGraphics( ops, OPS, base );
			const { items, rotated } = readItems( content, page, base, readTags( tree ), readLinks( annotations, base ) );
			chars += items.reduce( ( s, i ) => s + i.text.length, 0 );
			if ( chars > limits.chars ) {
				throw new ConversionError( 'TEXT_TOO_LONG' );
			}
			const pictures = [];
			for ( const box of mergeBoxes( images ) ) {
				const w = box.x1 - box.x0, h = box.y1 - box.y0;
				const fullPage = w > 0.9 * view.width && h > 0.9 * view.height;
				const picture = { ...box, fullPage, file: null };
				const margin = box.y1 < 0.1 * view.height || box.y0 > 0.9 * view.height;
				if ( w < 24 || h < 24 || w * h < 900 ) {
					continue; // rules, bullets and spacer images carry no content
				}
				if ( ! fullPage && ! margin ) {
					if ( renderer && imageCount < limits.images ) {
						picture.file = await renderer( page, box, ++imageCount );
					}
					if ( ! picture.file ) {
						skipped++;
					}
				}
				picture.margin = margin;
				pictures.push( picture );
			}
			pages.push( { page: n, width: view.width, height: view.height, rotation: page.rotate, items, shapes, pictures, rotated } );
			page.cleanup();
			progress( n, doc.numPages );
		}
		const info = meta.info || {};
		return {
			pages, outline: await readOutline( doc ).catch( () => [] ), skippedImages: skipped,
			tagged: !! ( await doc.getMarkInfo().catch( () => null ) )?.Marked,
			info: {
				title: cleanText( info.Title ).trim(), author: cleanText( info.Author ).trim(), language: cleanText( info.Language ).trim(),
				created: pdfDate( info.CreationDate ), modified: pdfDate( info.ModDate ), producer: cleanText( info.Producer ).trim(), pages: doc.numPages,
			},
		};
	} finally {
		await task.destroy().catch( () => {} );
	}
}
