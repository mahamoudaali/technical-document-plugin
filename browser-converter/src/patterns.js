/**
 * Every textual pattern the converter relies on, in one reviewable place. They describe conventions of Greek and
 * English official documents. None of them refers to a particular document.
 */

/* Greek capitals that are drawn exactly like Latin ones. Authors (and fonts) mix them: "Ι." may be Latin I or Greek Iota. */
const ROMAN = '[IVXΙΧ]{1,6}';

const KEYWORDS_1 = 'ΚΕΦΑΛΑΙΟ|ΜΕΡΟΣ|ΠΑΡΑΡΤΗΜΑ|ΠΡΟΣΑΡΤΗΜΑ|ΤΙΤΛΟΣ|ΒΙΒΛΙΟ|CHAPTER|PART|ANNEX|APPENDIX|SCHEDULE';
const KEYWORDS_2 = 'ΕΝΟΤΗΤΑ|ΤΜΗΜΑ|SECTION';
const KEYWORDS_3 = 'ΑΡΘΡΟ|ARTICLE';
const ORDINALS = 'ΠΡΩΤΟ|ΔΕΥΤΕΡΟ|ΤΡΙΤΟ|ΤΕΤΑΡΤΟ|ΠΕΜΠΤΟ|ΕΚΤΟ|ΕΒΔΟΜΟ|ΟΓΔΟΟ|ΕΝΑΤΟ|ΔΕΚΑΤΟ|ΠΡΩΤΗ|ΔΕΥΤΕΡΗ|ΤΡΙΤΗ|ONE|TWO|THREE|FOUR|FIVE|SIX';

/** Upper-case, accent-free form for keyword tests. Length is preserved for composed Greek and Latin letters. */
export const plainUpper = ( s ) => s.normalize( 'NFD' ).replace( /\p{Mn}/gu, '' ).toUpperCase();

const KEYWORD_RE = new RegExp( `^(?:(${ KEYWORDS_1 })|(${ KEYWORDS_2 })|(${ KEYWORDS_3 }))(?:\\s+((?:\\d+(?:\\.\\d+)*|[Α-ΩA-Z]{1,3}\\d{0,2}|${ ORDINALS }))['΄΄´’]?)?\\s*(?:[:.\\-–—]\\s*(.*)|(.*))$`, 'u' );
const DECIMAL_RE = /^(\d{1,2}(?:\.\d{1,2}){0,5})(\.?)\)?\s+(\S.*)$/u;
const ROMAN_RE = new RegExp( `^(${ ROMAN })[.:]\\s*(\\S.*)$`, 'u' );
const LETTER_RE = /^((?:[Α-ΩA-Z]|ΣΤ|ΙΑ|ΙΒ|ΙΓ)\d{0,2})['΄´’]?[.:)]\s*(\S.*)$/u;

/**
 * Read a section number at the start of a line.
 * @returns {{kind:string, number:string, depth:number, rest:string}|null}
 */
export function sectionNumber( text ) {
	const t = text.trim();
	let m = DECIMAL_RE.exec( t );
	if ( m ) {
		// A lone integer needs its full stop: "3. Scope" is a section, "3 months" is a sentence.
		const depth = m[ 1 ].split( '.' ).length;
		if ( depth === 1 && ! m[ 2 ] ) {
			return null;
		}
		return /^\p{L}/u.test( m[ 3 ].replace( /^[«"“([]/, '' ) ) ? { kind: 'decimal', number: m[ 1 ], depth, rest: m[ 3 ] } : null;
	}
	m = KEYWORD_RE.exec( plainUpper( t ) );
	if ( m ) {
		const tier = m[ 1 ] ? 1 : m[ 2 ] ? 2 : 3;
		const rest = m[ 5 ] ?? m[ 6 ] ?? '';
		// "Τμήμα Α: Τίτλος" is a heading; "Τμήμα της υπηρεσίας" is prose. Without an enumerator only "ΠΑΡΑΡΤΗΜΑ" stands alone.
		if ( m[ 4 ] || ( tier === 1 && ! rest.trim() ) ) {
			return { kind: 'keyword' + tier, number: ( m[ 4 ] || '' ), depth: tier, rest };
		}
		return null;
	}
	m = ROMAN_RE.exec( t );
	if ( m && ! /^[ΙI]$/.test( m[ 1 ] ) ) {
		return { kind: 'roman', number: m[ 1 ], depth: 2, rest: m[ 2 ] };
	}
	m = LETTER_RE.exec( t );
	if ( m ) {
		// "Ι" on its own is ambiguous (Greek letter or Roman one); the caller resolves it from its neighbours.
		return { kind: 'letter', number: m[ 1 ], depth: 1, rest: m[ 2 ] };
	}
	return null;
}

export const BULLET_RE = /^\s*([•◦▪▫‣●○■□◆◇✓✔➢➤►▶\uf0b7\uf0a7\uf0fc\uf0d8–—\-*·])\s+(?=\S)/u;
export const ORDERED_RE = /^\s*(\(?)(\d{1,3}|[a-z]|[ivx]{1,5}|[α-ω]|στ)([.)])\s+(?=\S)/u;
export const PAGE_NUM_RE = /^\s*[-–—]?\s*(?:page|σελίδα|σελ\.?)?\s*\d{1,4}(?:\s*(?:of|\/|από)\s*\d{1,4})?\s*[-–—]?\s*$/iu;
export const TOC_TITLE_RE = /^\s*(table of contents|contents|πίνακας περιεχομένων|περιεχόμενα)\s*:?\s*$/iu;
export const TOC_ENTRY_RE = /(?:\.{3,}|…+|(?:\.\s){3,}|\s{1,})\s*\d{1,4}\s*$/u;
export const TOC_LEADER_RE = /(?:\.{4,}|…{2,}|(?:\.\s){4,})\s*\d{1,4}\s*$/u;
export const SENTENCE_END = /[.!?;;·:,»”"]\s*$/u;
export const PARA_END = /[.!?;;:·»”")]\s*$/u;
export const CAPTION_RE = /^\s*(figure|fig\.?|table|chart|diagram|εικόνα|σχήμα|πίνακας|διάγραμμα|γράφημα)\s*[\dΑ-ΩA-Z]{1,3}(?:[.\d]*)\s*[.:)\-–—]/iu;
export const NOTE_RE = /^\s*(\d{1,3}|[*†‡§])[\s.)]*(?=\S)/u;

export const VERSION_RE = /(?:^|[^\p{L}])(έκδοση|εκδοση|αναθεώρηση|αναθεωρηση|version|revision|rev\.)\s*[:\-–]?\s*v?(\d{1,3}(?:\.\d{1,3}){0,3})(?![\d./]|\s*[/.]\d)/iu;
export const VERSION_LINE_RE = /^\s*(?:έκδοση|εκδοση|αναθεώρηση|αναθεωρηση|version|revision|rev\.)\s*[:\-–]?\s*v?\d{1,3}(?:\.\d{1,3}){0,3}\s*$/iu;
export const DATE = String.raw`\d{1,2}[/.\-]\d{1,2}[/.\-]\d{2,4}|\d{4}-\d{2}-\d{2}|\d{1,2}(?:η|ης)?\s+\p{L}{3,12}\s+\d{4}`;
export const ISSUE_DATE_RE = new RegExp( String.raw`(ημερομηνία(?:\s+(?:έκδοσης|δημοσίευσης|ισχύος))?|ημ\/νία(?:\s+έκδοσης)?|date(?:\s+of\s+(?:issue|publication))?|publication\s+date|issue\s+date|issued)\s*[:\-–]?\s*(${ DATE })`, 'iu' );
const MONTHS = 'Ιανουάριος|Φεβρουάριος|Μάρτιος|Απρίλιος|Μάιος|Ιούνιος|Ιούλιος|Αύγουστος|Σεπτέμβριος|Οκτώβριος|Νοέμβριος|Δεκέμβριος|January|February|March|April|May|June|July|August|September|October|November|December';
export const DATE_LINE_RE = new RegExp( String.raw`^\s*(${ DATE }|(?:${ MONTHS })\s+\d{4})\s*$`, 'iu' );

/* Letterhead of a Greek or Cypriot authority: the name of the state, then the offices in descending order. */
const OFFICE = '(?:ΥΠΟΥΡΓΕΙΟ|ΥΦΥΠΟΥΡΓΕΙΟ|ΓΕΝΙΚΗ|ΔΙΕΥΘΥΝΣΗ|ΤΜΗΜΑ|MINISTRY|DEPUTY MINISTRY|DIRECTORATE|DEPARTMENT)(?=\\s)';
export const STATE_RE = new RegExp( `^(?:ΚΥΠΡΙΑΚΗ ΔΗΜΟΚΡΑΤΙΑ|ΕΛΛΗΝΙΚΗ ΔΗΜΟΚΡΑΤΙΑ|REPUBLIC OF CYPRUS|HELLENIC REPUBLIC)(?:$|\\s+${ OFFICE })`, 'u' );
export const OFFICE_RE = new RegExp( `^${ OFFICE }`, 'u' );
export const IDENTIFIER_RE = /(?:^|[^\p{L}])(διαδικασία|έντυπο|κωδικός(?:\s+εγγράφου)?|αρ\.\s*εγγράφου|document(?:\s+(?:no|number|id|code))?|form|procedure|reference|ref)\.?\s*[:.]?\s*((?=[^\s:]*\d)\p{Lu}[\p{L}\d]{0,7}(?:[._\-/][\p{L}\d]{1,8}){0,5})(?![\p{L}\d])/iu;
export const AUTHORITY_RE = /^\s*(?:εκδούσα αρχή|εκδότης|φορέας έκδοσης|issuing authority|issued by|publisher)\s*[:\-–]\s*(\S.{2,160})$/iu;

/* A full stop after one of these is an abbreviation ("με αριθ. 2021/241", "του ν. 4449/2017"), not the end of a sentence. */
const ABBREVIATION_RE = /(?:^|[\s(])(?:αριθ|αρ|άρθ|αρθ|παρ|περ|εδ|ν|π\.δ|κ\.υ\.α|υ\.α|βλ|σελ|πχ|π\.χ|no|nr|art|par|sec|pp?|e\.g|i\.e|cf)\.\s*$/iu;
export const endsParagraph = ( t ) => PARA_END.test( t ) && ! ABBREVIATION_RE.test( t );
