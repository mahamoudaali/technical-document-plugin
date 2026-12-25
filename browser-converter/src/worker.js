/**
 * Dedicated worker: all parsing happens here, so the admin screen stays responsive and "Cancel" is worker.terminate().
 * PDF.js opens its own nested worker, which ends together with this one.
 *
 * in : {type:'convert', bytes:ArrayBuffer, config:{lib, worker, cmaps, fonts, icc, wasm, limits}}
 * out: {type:'progress', stage, done, total} | {type:'done', ir, images:[{name, data}]} | {type:'error', code}
 */
import { convert } from './convert.js';

const MAX_IMAGE_SIDE = 2000;

/** PDF.js draws through this instead of <canvas> elements, which do not exist in a worker. */
class OffscreenFactory {
	create( width, height ) {
		const canvas = new OffscreenCanvas( Math.max( 1, width ), Math.max( 1, height ) );
		return { canvas, context: canvas.getContext( '2d' ) };
	}
	reset( target, width, height ) {
		target.canvas.width = Math.max( 1, width );
		target.canvas.height = Math.max( 1, height );
	}
	destroy( target ) {
		target.canvas.width = target.canvas.height = 0;
		target.canvas = target.context = null;
	}
}

class NoFilters {
	addFilter() { return 'none'; }
	addHCMFilter() { return 'none'; }
	addAlphaFilter() { return 'none'; }
	addLuminosityFilter() { return 'none'; }
	addKnockoutFilter() { return 'none'; }
	addHighlightHCMFilter() { return 'none'; }
	destroy() {}
}

/** Pictures are re-drawn and re-encoded as PNG: no original image bytes (or anything hidden in them) are passed on. */
function pictureRenderer( images ) {
	return async ( page, box, n ) => {
		if ( typeof OffscreenCanvas === 'undefined' ) {
			return null;
		}
		const w = box.x1 - box.x0, h = box.y1 - box.y0;
		const scale = Math.min( 2, MAX_IMAGE_SIDE / Math.max( w, h ) );
		const viewport = page.getViewport( { scale, offsetX: -box.x0 * scale, offsetY: -box.y0 * scale } );
		const canvas = new OffscreenCanvas( Math.ceil( w * scale ), Math.ceil( h * scale ) );
		try {
			await page.render( { canvas: null, canvasContext: canvas.getContext( '2d' ), viewport, background: '#ffffff' } ).promise;
			const data = await ( await canvas.convertToBlob( { type: 'image/png' } ) ).arrayBuffer();
			const name = `img-${ String( n ).padStart( 4, '0' ) }.png`;
			images.push( { name, data } );
			return name;
		} catch {
			return null; // reported to the editor as "picture could not be copied"
		} finally {
			canvas.width = canvas.height = 0;
		}
	};
}

self.addEventListener( 'message', async ( event ) => {
	const { type, bytes, config } = event.data || {};
	if ( type !== 'convert' ) {
		return;
	}
	try {
		let pdfjs;
		try {
			pdfjs = await import( config.lib );
		} catch {
			throw Object.assign( new Error( 'library' ), { code: 'WORKER_MISSING' } );
		}
		pdfjs.GlobalWorkerOptions.workerSrc = config.worker;
		const images = [];
		const ir = await convert( pdfjs, new Uint8Array( bytes ), {
			limits: config.limits,
			renderer: pictureRenderer( images ),
			progress: ( stage, done, total ) => self.postMessage( { type: 'progress', stage, done, total } ),
			options: {
				cMapUrl: config.cmaps, cMapPacked: true, standardFontDataUrl: config.fonts, iccUrl: config.icc, wasmUrl: config.wasm,
				useWorkerFetch: true, CanvasFactory: OffscreenFactory, FilterFactory: NoFilters,
			},
		} );
		self.postMessage( { type: 'done', ir, images }, images.map( ( i ) => i.data ) );
	} catch ( e ) {
		// Only the code leaves the worker. A message could quote document text.
		self.postMessage( { type: 'error', code: typeof e?.code === 'string' ? e.code : 'READ_FAILED' } );
	}
} );
