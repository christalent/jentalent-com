<?php
declare(strict_types=1);

const SENDER = 'jen@jentalent.com';
const RECIPIENTS = ['primary' => 'jen@jentalent.com', 'copy' => 'jeniffer@jeniffer.org'];
const STORE_DIR = '/home/tmp/appointment-requests'; // outside the webroot
const REQUEST_DAYS = 14;
const DELIVERY_DAYS = 90;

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

// mail() returning true only means the host queued the message. Keep a short-lived
// private copy so a request that never arrives can still be recovered.
$reference = strtoupper(bin2hex(random_bytes(4)));
$store = null;
try {
    umask(0007); // the SSH user is in group web and needs to read this
    if (!is_dir(STORE_DIR)) {
        @mkdir(STORE_DIR, 0770);
    }
    $store = new PDO('sqlite:' . STORE_DIR . '/requests.sqlite');
    $store->exec('PRAGMA busy_timeout=3000');
    $store->exec('PRAGMA secure_delete=ON');
    $store->exec('CREATE TABLE IF NOT EXISTS requests (reference TEXT PRIMARY KEY,
        created INTEGER, name TEXT, email TEXT, phone TEXT, town TEXT, preferred TEXT)');
    // No customer details belong in this table.
    $store->exec('CREATE TABLE IF NOT EXISTS deliveries (reference TEXT, created INTEGER,
        recipient TEXT, accepted INTEGER, error TEXT)');
    @chmod(STORE_DIR . '/requests.sqlite', 0660); // SQLite creates files as 0644 at most
    $store->exec('DELETE FROM requests WHERE created < ' . (time() - REQUEST_DAYS * 86400));
    $store->exec('DELETE FROM deliveries WHERE created < ' . (time() - DELIVERY_DAYS * 86400));
    $store->prepare('INSERT INTO requests VALUES (?, ?, ?, ?, ?, ?, ?)')->execute(
        [$reference, time(), $fields['name'], $fields['email'], $fields['phone'],
            $fields['town'], $fields['when']]);
} catch (PDOException $error) {
    // Storage is a safety net. Never let it stop the email.
    error_log('appointment: could not store request ' . $reference);
}

$body = "Appointment request from jentalent.com\n\n";
foreach ($fields as $key=>$value) {
    $body .= ucfirst($key) . ': ' . $value . "\n";
}
$body .= "\nReference: $reference\n";
$headers = [
    'From' => 'Jeniffer Talent Website <' . SENDER . '>',
    'Reply-To' => $fields['email'],
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
];

// Separate messages, not a Bcc header: neither copy can reveal the other address,
// and each result is recorded. -f sets the envelope sender (Return-Path) that SPF
// checks. It must stay on jentalent.com to align with the From header for DMARC.
$accepted = 0;
foreach (RECIPIENTS as $label=>$address) {
    error_clear_last();
    $sent = @mail($address, 'Notary appointment request', wordwrap($body, 72), $headers, '-f' . SENDER);
    $accepted += (int) $sent;
    $problem = $sent ? '' : preg_replace('/\S+@\S+/', '[address]', error_get_last()['message'] ?? 'mail() returned false');
    try {
        $store?->prepare('INSERT INTO deliveries VALUES (?, ?, ?, ?, ?)')
            ->execute([$reference, time(), $label, (int) $sent, $problem]);
    } catch (PDOException $error) {
        error_log('appointment: could not record delivery ' . $reference);
    }
}
if ($accepted === 0) {
    stopRequest(503, 'Email is temporarily unavailable. Please call instead.');
}
header('Location: /thanks.html', true, 303);
exit;
