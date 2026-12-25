import test from 'node:test';
import assert from 'node:assert/strict';
import { sectionNumber, VERSION_RE, endsParagraph } from '../src/patterns.js';
import { detectLanguage, fixGreekMu, fold, SAFE_HREF } from '../src/util.js';

test( 'decimal numbers give the depth of a heading', () => {
	for ( const [ text, depth ] of [ [ '1. Σκοπός', 1 ], [ '1.1 Εισαγωγή', 2 ], [ '3.2.1 Δικαιώματα', 3 ] ] ) {
		assert.equal( sectionNumber( text )?.depth, depth, text );
	}
} );

test( 'Greek and English structure words and letters are recognised', () => {
	for ( const text of [ 'ΚΕΦΑΛΑΙΟ Α', 'Κεφάλαιο 2: Ορισμοί', 'ΜΕΡΟΣ ΠΡΩΤΟ', 'Άρθρο 1', 'Ενότητα Α', 'Τμήμα Β', 'Παράρτημα Α', 'ΠΑΡΑΡΤΗΜΑ', 'Α. Αντικείμενο', 'Β. Προϋπολογισμός', 'Annex I', 'Chapter 3' ] ) {
		assert.ok( sectionNumber( text ), text );
	}
} );

test( 'a lone number without a full stop is not enough', () => {
	assert.equal( sectionNumber( '3 μήνες από την υπογραφή' ), null );
} );

test( 'dates, laws and amounts are not section numbers', () => {
	for ( const text of [ '15/03/2024', '4449/2017', '1.000,00 €', '12.03.2024' ] ) {
		assert.ok( ! sectionNumber( text ), text );
	}
} );

test( 'version labels in both languages', () => {
	for ( const [ text, version ] of [ [ 'Έκδοση 1.1', '1.1' ], [ 'Έκδοση: 1.2', '1.2' ], [ 'ΕΚΔΟΣΗ 1.3', '1.3' ], [ 'Αναθεώρηση 2', '2' ], [ 'Version 2.1', '2.1' ] ] ) {
		assert.equal( text.match( VERSION_RE )?.[ 2 ], version, text );
	}
} );

test( 'an abbreviation does not end a paragraph', () => {
	assert.equal( endsParagraph( 'σύμφωνα με την αριθ.' ), false );
	assert.equal( endsParagraph( 'Το έργο ολοκληρώθηκε.' ), true );
} );

test( 'Greek text keeps its letters', () => {
	assert.equal( fixGreekMu( 'τ\u00B5ήμα' ), 'τμήμα' );
	assert.equal( fixGreekMu( '5 \u00B5m' ), '5 \u00B5m' );
	assert.equal( fold( 'Σκοπός' ), fold( 'ΣΚΟΠΟΣ' ) );
	const lang = detectLanguage( 'Οι οδηγίες αφορούν το σύστημα API και το web portal της υπηρεσίας' );
	assert.equal( lang.lang, 'el' );
} );

test( 'only harmless link targets are kept', () => {
	for ( const ok of [ 'https://example.org/a', 'mailto:a@example.org', 'tel:+35722000000' ] ) {
		assert.ok( SAFE_HREF.test( ok ), ok );
	}
	for ( const no of [ 'javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', ' vbscript:x' ] ) {
		assert.ok( ! SAFE_HREF.test( no ), no );
	}
} );
