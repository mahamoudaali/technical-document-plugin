/**
 * Runs on the admin import screen. Starts the worker, relays progress, enforces the time limit and maps every way a
 * worker can die to a stable error code. Exposed as window.TDPUBPdf (a plain script, no inline code needed).
 */
const REQUIRED = {
	Worker: () => typeof Worker === 'function',
	WebAssembly: () => typeof WebAssembly === 'object',
	'Promise.withResolvers or polyfill': () => typeof Promise === 'function',
	'Blob.arrayBuffer': () => typeof Blob === 'function' && typeof Blob.prototype.arrayBuffer === 'function',
};

export function supported() {
	return Object.values( REQUIRED ).every( ( test ) => {
		try {
			return test();
		} catch {
			return false;
		}
	} );
}

const failure = ( code ) => Object.assign( new Error( code ), { code } );

/**
 * @param {Blob}   file
 * @param {Object} config   URLs and limits printed by PHP
 * @param {Object} handlers {progress(stage, done, total)}
 * @returns {{promise:Promise<{ir:Object, images:Array}>, cancel:Function}}
 */
export function convertFile( file, config, { progress = () => {} } = {} ) {
	let worker = null, timer = null, finish;
	const promise = new Promise( ( resolve, reject ) => {
		finish = ( error, value ) => {
			clearTimeout( timer );
			worker?.terminate(); // frees the worker, PDF.js and every page buffer
			worker = null;
			return error ? reject( error ) : resolve( value );
		};
		if ( ! supported() ) {
			finish( failure( 'UNSUPPORTED_BROWSER' ) );
			return;
		}
		if ( ! file.size ) {
			finish( failure( 'EMPTY_FILE' ) );
			return;
		}
		if ( file.size > config.limits.bytes ) {
			finish( failure( 'FILE_TOO_LARGE' ) );
			return;
		}
		file.arrayBuffer().then( ( bytes ) => {
			let alive = false;
			try {
				worker = new Worker( config.converter, { type: 'module', name: 'tdpub-pdf' } );
			} catch {
				finish( failure( 'WORKER_MISSING' ) );
				return;
			}
			worker.onerror = ( e ) => {
				e.preventDefault?.();
				finish( failure( alive ? 'READ_FAILED' : 'WORKER_MISSING' ) );
			};
			worker.onmessage = ( { data } ) => {
				if ( data?.type === 'progress' ) {
					alive = true;
					progress( data.stage, data.done, data.total );
				} else if ( data?.type === 'done' ) {
					finish( null, { ir: data.ir, images: data.images } );
				} else if ( data?.type === 'error' ) {
					finish( failure( data.code ) );
				}
			};
			timer = setTimeout( () => finish( failure( alive ? 'TIMEOUT' : 'WORKER_MISSING' ) ), config.limits.millis + 15000 );
			worker.postMessage( { type: 'convert', bytes, config }, [ bytes ] );
		}, () => finish( failure( 'READ_FAILED' ) ) );
	} );
	return { promise, cancel: () => finish( failure( 'CANCELLED' ) ) };
}

if ( typeof window !== 'undefined' ) {
	window.TDPUBPdf = { convertFile, supported };
}
