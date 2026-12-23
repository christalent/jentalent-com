<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');

function stopRequest(int $status, string $reason): never {
    http_response_code($status);
    echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Appointment request</title><link rel="stylesheet" href="/evergreen-v1.css">';
    echo '<article><h1>Request not sent</h1><p>', $reason, '</p>';
    echo '<p><a href="/contact.html">Return to the form</a> or call <a href="tel:+13604301113">(360) 430-1113</a>.</p></article></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    stopRequest(405, 'Please use the appointment form.');
}
if (($_POST['website'] ?? '') !== '' || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    stopRequest(400, 'Please submit directly from the contact page.');
}

$fields = [];
foreach (['name'=>80, 'email'=>200, 'phone'=>30, 'town'=>80, 'when'=>100] as $key=>$limit) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > $limit * 4 ||
        preg_match('/[\x00-\x1f\x7f]/', $value) || ($key !== 'phone' && trim($value) === '')) {
        stopRequest(422, 'Check your name, email, town and preferred time.');
    }
    $fields[$key] = trim($value);
}
if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL) ||
    !preg_match('/^[0-9 ().+x-]{0,30}$/iD', $fields['phone'])) {
    stopRequest(422, 'Check your email address and phone number.');
}

// Limit submissions without storing messages, raw IPs or contact details.
try {
    umask(0077);
    $db = new PDO('sqlite:/home/tmp/appointment-limits.sqlite');
    $db->exec('PRAGMA busy_timeout=3000');
    $db->exec('CREATE TABLE IF NOT EXISTS limits (sender TEXT PRIMARY KEY, hour INTEGER, hits INTEGER)');
    $hour = intdiv(time(), 3600);
    $db->exec("DELETE FROM limits WHERE hour < $hour");
    $sender = hash('sha256', $hour . ':' . $_SERVER['REMOTE_ADDR']);
    $count = $db->prepare('INSERT INTO limits VALUES (?, ?, 1)
        ON CONFLICT(sender) DO UPDATE SET hits=hits+1');
    $count->execute([$sender, $hour]);
    $read = $db->prepare('SELECT hits FROM limits WHERE sender=?');
    $read->execute([$sender]);
    $hits = $read->fetchColumn();
    $read->closeCursor();
} catch (PDOException $error) {
    stopRequest(503, 'Scheduling is temporarily unavailable. Please call instead.');
}
if ($hits > 5) {
    stopRequest(429, 'Too many requests. Please try again in an hour.');
}

$body = "Appointment request from jentalent.com\n\n";
foreach ($fields as $key=>$value) {
    $body .= ucfirst($key) . ': ' . $value . "\n";
}
$headers = [
    'From' => 'Jeniffer Talent Website <jen@jentalent.com>',
    'Bcc' => 'jeniffer@jeniffer.org',
    'Reply-To' => $fields['email'],
    'Content-Type' => 'text/plain; charset=UTF-8',
];
if (!mail('jen@jentalent.com', 'Notary appointment request', wordwrap($body, 72), $headers)) {
    stopRequest(503, 'Email is temporarily unavailable. Please call instead.');
}
header('Location: /thanks.html', true, 303);
exit;
