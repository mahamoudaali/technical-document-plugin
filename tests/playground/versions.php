<?php
// Run only on a disposable site after the Playground import fixtures.
require '/wordpress/wp-load.php';
use TechDocPublisher\Lifecycle as L;
use TechDocPublisher\Summary;
use TechDocPublisher\Importer;
wp_set_current_user(1);
function verify_revision($ok, $label) {
    if (!$ok || is_wp_error($ok)) {
        throw new RuntimeException($label . (is_wp_error($ok) ? $ok->get_error_message() : ''));
    }
}
function edition($version, $auto = true) {
    $text = "The archive records this particular edition number $version.";
    $ir = [
        'source' => ['kind' => 'docx', 'language' => 'en'],
        'flags' => [], 'removed' => [],
        'metadata' => ['title' => ['text' => 'Annual handbook'], 'version' => ['text' => $version]],
        'blocks' => [['type' => 'paragraph', 'runs' => [['text' => $text]]]]
    ];
    $job = ['id' => 999, 'user_id' => 1, 'family_id' => '', 'attachment_id' => 0,
            'lang' => 'en', 'sha256' => hash('sha256', $text), 'options' => wp_json_encode(['auto_match' => $auto])];
    return Importer::create_draft($ir, '/tmp', $job);
}
$one = edition('1.0');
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
update_option('blogname', 'Version tests passed');
