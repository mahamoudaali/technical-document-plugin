/** Reads the synthetic PDFs of the project (tests/fixtures/pdf) with the real PDF.js. Browser behaviour is tested in tests/e2e. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { convert } from '../src/convert.js';
import { NODE_OPTIONS, pdfjs } from '../scripts/node-convert.mjs';

const file = ( name ) => fileURLToPath( new URL( `../../tests/fixtures/pdf/${ name }`, import.meta.url ) );
const read = async ( name, limits ) => convert( pdfjs, new Uint8Array( await readFile( file( name ) ) ), { options: NODE_OPTIONS, limits } );
const text = ( b ) => ( b.runs || [] ).map( ( r ) => r.text ).join( '' );
const headings = ( ir ) => ir.blocks.filter( ( b ) => b.type === 'heading' ).map( ( b ) => [ b.level, text( b ) ] );

test( 'Greek document: structure, metadata and complete text', async () => {
	const ir = await read( 'guidelines_el.pdf' );
	assert.equal( ir.source.language, 'el' );
	assert.equal( ir.metadata.title.text, 'Δείγμα Τεχνικών Οδηγιών για Ομάδες Υπηρεσιών' );
	assert.equal( ir.metadata.version.text, '1.0' );
	assert.equal( ir.metadata.date, null, 'the creation date of the file is not an official date' );
	assert.deepEqual( headings( ir ).slice( 3, 6 ), [ [ 1, '4 Διαχείριση πηγαίου κώδικα και εξαρτήσεων' ], [ 2, '4.1 Κυριότητα και παράδοση πηγαίου κώδικα' ], [ 2, '4.2 Εξωτερικά πακέτα' ] ] );
	assert.equal( ir.summary.tables, 1 );
	assert.equal( ir.summary.footnotes, 1 );
	assert.ok( ir.verification.coverage > 0.99 );
} );

test( 'the title, the printed contents and running lines are not repeated in the body', async () => {
	const ir = await read( 'guidelines_en.pdf' );
	const body = ir.blocks.map( text );
	assert.ok( ! body.includes( ir.metadata.title.text ) );
	assert.ok( ! body.some( ( t ) => /\.{6}|^Page \d+ of \d+$/.test( t ) ) );
	const kinds = new Set( ir.removed.map( ( r ) => r.kind ) );
	assert.ok( kinds.has( 'source_toc' ) && kinds.has( 'running_header' ), 'removed text is recorded' );
} );

test( 'the same bytes always give the same result', async () => {
	assert.deepEqual( await read( 'guidelines_el_v2.pdf' ), await read( 'guidelines_el_v2.pdf' ) );
} );

for ( const [ name, code ] of [ [ 'encrypted.pdf', 'PASSWORD' ], [ 'scanned_el.pdf', 'NO_TEXT' ], [ 'scanned_en.pdf', 'NO_TEXT' ], [ 'truncated.pdf', 'CORRUPT_PDF' ], [ 'not_a_pdf.pdf', 'NOT_PDF' ], [ 'image_as_pdf.pdf', 'NOT_PDF' ] ] ) {
	test( `${ name } is refused with ${ code }`, async () => {
		await assert.rejects( read( name ), ( e ) => e.code === code );
	} );
}

test( 'limits', async () => {
	await assert.rejects( convert( pdfjs, new Uint8Array(), { options: NODE_OPTIONS } ), ( e ) => e.code === 'EMPTY_FILE' );
	await assert.rejects( read( 'guidelines_en.pdf', { bytes: 100 } ), ( e ) => e.code === 'FILE_TOO_LARGE' );
	await assert.rejects( read( 'guidelines_en.pdf', { pages: 2 } ), ( e ) => e.code === 'TOO_MANY_PAGES' );
	await assert.rejects( read( 'guidelines_en.pdf', { chars: 50 } ), ( e ) => e.code === 'TEXT_TOO_LONG' );
	await assert.rejects( read( 'guidelines_en_long.pdf', { millis: 1 } ), ( e ) => e.code === 'TIMEOUT' );
} );

test( 'bullets drawn as shapes become a list when the PDF is tagged', async () => {
	const ir = await convert( pdfjs, new Uint8Array( await readFile( new URL( '../../demo/files/rooms-1.1.pdf', import.meta.url ) ) ), { options: NODE_OPTIONS } );
	const list = ir.blocks.find( ( b ) => b.type === 'list' );
	assert.deepEqual( list.items.map( ( i ) => text( i ) ), [ 'door opening of at least 90 centimetres', 'space for a wheelchair at every table', 'an accessible toilet on the same floor' ] );
} );

test( 'letterhead, contents entries on two lines and small print in tables do not disturb title, headings or levels', async () => {
	const ir = await read( 'letterhead_el.pdf' );
	assert.equal( ir.metadata.title.text, 'ΚΩΔΙΚΑΣ ΠΡΑΚΤΙΚΗΣ ΓΙΑ ΤΗ ΧΡΗΣΗ ΤΩΝ ΚΗΠΩΝ' );
	assert.equal( ir.metadata.date.text, 'Σεπτέμβριος 2025' );
	assert.deepEqual( headings( ir ), [ [ 1, '1. Εισαγωγή' ], [ 1, '2. Κανόνες χρήσης' ], [ 1, 'Παράρτημα Ι - Συχνές ερωτήσεις' ], [ 1, 'Παράρτημα ΙΙ - Στοιχεία επικοινωνίας' ] ] );
	assert.ok( ir.blocks.some( ( b ) => text( b ).startsWith( 'ΚΥΠΡΙΑΚΗ ΔΗΜΟΚΡΑΤΙΑ' ) ), 'the letterhead stays in the text' );
	assert.equal( ir.blocks.filter( ( b ) => b.type === 'paragraph' && text( b ) === 'ΖΩΝΕΣ ΚΑΙ ΥΠΕΥΘΥΝΟΙ' ).length, 2, 'the label of a table is text, not a section' );
	assert.ok( ir.verification.coverage > 0.99 );
} );
