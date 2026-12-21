<?php
// Run only on a disposable site after the Playground import fixtures.
require (getenv('WP_ROOT') ?: '/wordpress') . '/wp-load.php';
use TechDocPublisher\Review;
use TechDocPublisher\Repository;
use TechDocPublisher\Settings;
use TechDocPublisher\Lifecycle as L;
use TechDocPublisher\Summary;
use TechDocPublisher\Importer;
wp_set_current_user(1);
function verify_revision($ok, $label) {
    if (!$ok || is_wp_error($ok)) {
        throw new RuntimeException($label . (is_wp_error($ok) ? $ok->get_error_message() : ''));
    }
}
function edition($version, $auto = true, $lang = 'en', $family = '') {
    $greek = $lang === 'el';
    $text = $greek ? 'Χρησιμοποιήστε την τρέχουσα έκδοση κατά την προετοιμασία της τεκμηρίωσης.' : ($version ? "Edition $version outlines the document review process." : "Use the current edition when preparing documentation.");
    $ir = [
        'source' => ['kind' => 'docx', 'language' => $lang],
        'flags' => [], 'removed' => [],
        'metadata' => ['title' => ['text' => $greek ? 'Ετήσιο εγχειρίδιο' : 'Annual handbook'], 'version' => ['text' => $version]],
        'blocks' => [
            ['type'=>'heading','level'=>1,'runs'=>[['text'=>$greek ? 'Σκοπός' : 'Purpose']]],
            ['type'=>'paragraph','runs'=>[['text'=>$text]]],
            ['type'=>'heading','level'=>1,'runs'=>[['text'=>$greek ? 'Έλεγχος εγγράφων' : 'Document review']]],
            ['type'=>'paragraph','runs'=>[['text'=>$greek ? 'Ελέγξτε την έκδοση και την ημερομηνία πριν από τη δημοσίευση.' : 'Check the version number and date before publication.']]]
        ]
    ];
    $job = ['id' => 999, 'user_id' => 1, 'family_id' => $family, 'attachment_id' => 0,
            'lang' => $lang, 'sha256' => hash('sha256', $text), 'options' => wp_json_encode(['auto_match' => $auto])];
    $id = Importer::create_draft($ir, '/tmp', $job);
    verify_revision($id, 'Import');
    verify_revision(is_wp_error(L::publish_version($id)), 'Block unapproved draft');
    verify_revision(is_wp_error(Review::change($id, 'approve')), 'Missing fields');
    $file = wp_upload_bits("sample-$id.pdf", null, "%PDF-1.4 $id");
    $attachment = wp_insert_attachment(['post_title'=>'fixture', 'post_mime_type'=>'application/pdf'], $file['file'], $id);
    foreach (['description'=>($greek ? 'Οδηγός για την αναθεώρηση εγγράφων' : 'A guide to reviewing documents'),'owner'=>'EA','keywords'=>'governance','pdf_id'=>$attachment,'pub_date'=>'2026-12-01'] as $key=>$value) {
        update_post_meta($id, L::M . $key, $value);
    }
    wp_set_object_terms($id, $greek ? 'Πρότυπα' : 'Standards', Settings::taxonomies()['category']);
    wp_set_object_terms($id, 'Guideline', 'tdpub_type');
    verify_revision(Review::change($id, 'review'), 'Submit');
    verify_revision(Review::change($id, 'approve'), 'Approve');
    return $id;
}
$one = edition('1.0');
update_post_meta($one, L::M.'description', 'Modified');
verify_revision(is_wp_error(L::publish_version($one)), 'Stale approval');
verify_revision(Review::change($one, 'approve'), 'Reapprove');
verify_revision(L::publish_version($one), 'First publication');
$family = L::meta($one, 'family_id');
verify_revision(!L::match_title('Annual handbook', 'el', 1), 'Language isolation');
verify_revision(!L::match_title('Annual handbook', 'en', 0), 'Permission check');
$two = edition('');
$stale = edition('1.2');
verify_revision(L::meta($two, 'version') === '1.1' && L::current_for($family, 'en')->ID === $one, 'Draft match');
verify_revision(L::publish_version($two), 'Update publication');
verify_revision(is_wp_error(L::publish_version($stale)), 'Stale publication');
$old = edition('0.9');
verify_revision(L::publish_version($old), 'Historical import');
verify_revision(L::current_for($family, 'en')->ID === $two && count(L::history($two)) === 2, 'History');
verify_revision(str_contains(Summary::for_post(get_post($one)), '1.0'), 'Source-specific summary');
verify_revision(is_wp_error(L::publish_version(edition('1.0'))), 'Repeated number');
verify_revision(L::publish_version(edition('2.0', false)), 'Separate document');
verify_revision(!L::match_title('Annual handbook', 'en', 1), 'Ambiguous titles');
$el = edition('1.0', false, 'el', $family);
verify_revision(L::publish_version($el), 'Greek publication');
verify_revision(Repository::translation($two) === L::canonical_url($el), 'Translation');
verify_revision(count(Repository::records('en', ['s'=>'governance Guideline'])->posts) === 2, 'Metadata results');
verify_revision(count(Repository::records('el')) === 1, 'Greek results');
verify_revision(is_wp_error(Review::change($two, 'approve')), 'Live page cannot be approved again');
verify_revision(count(Repository::records('en', ['tax_query'=>[['taxonomy'=>'tdpub_type','field'=>'slug','terms'=>['guideline']]]])->posts) === 2, 'Filter current records');
verify_revision(count(Repository::records('en', ['s'=>'nonexistent'])->posts) === 0, 'No results');
verify_revision(str_contains(Repository::render(['lang'=>'el']), 'Αναζήτηση εγγράφων'), 'Greek controls');
if (getenv('WP_ROOT')) {
    $_SERVER['SERVER_NAME'] = 'localhost';
    global $wp_query, $wp_the_query;
    foreach (['en'=>$two, 'el'=>$el, 'old'=>$old] as $name=>$doc) {
        $wp_query = $wp_the_query = new WP_Query(['post_type'=>Settings::cpt(),'p'=>$doc]);
        ob_start();
        (static function () { include TDPUB_DIR . 'templates/single-technical-document.php'; })();
        $html = ob_get_clean();
        if ($name !== 'old') {
            verify_revision(str_contains($html, 'id="tdpub-toc-title"'), 'Contents generated from headings');
        }
        verify_revision(str_contains($html, 'id="tdpub-main"') && !str_contains($html, '<header') && !str_contains($html, '<footer'), 'Standalone document');
        verify_revision(str_contains($html, ['en'=>'Version history','el'=>'Ιστορικό εκδόσεων','old'=>'has been superseded'][$name]), 'Localised version history');
        file_put_contents(getenv('RUNNER_TEMP')."/document-$name.html", $html);
    }
}
verify_revision(Review::change($el, 'archive'), 'Archive Greek');
verify_revision(!Repository::translation($two), 'No restricted translation');
verify_revision(Review::change($two, 'unpublish'), 'Withdraw');
verify_revision(!L::current_for($family, 'en'), 'No stale current');
verify_revision(TechDocPublisher\Frontend::resolve_family(['tdpub_family'=>L::meta($two,'family_slug')]) === ['error'=>'404'], 'No fallback');
echo "Document review passed\n";
update_option('blogname', 'Version tests passed');
