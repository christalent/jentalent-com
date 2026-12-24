<?php
// Usage: ssh nfs-jentalent php -- status|list|purge < tools/appointment-requests.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
date_default_timezone_set('America/Los_Angeles');
$command = $argv[1] ?? 'status';
$file = '/home/tmp/appointment-requests/requests.sqlite';
if (!in_array($command, ['status', 'list', 'purge'], true)) {
    fwrite(STDERR, "Use status, list or purge.\n");
    exit(2);
}
if (!is_file($file)) {
    echo "No requests stored yet.\n";
    exit;
}
umask(0007);
$db = new PDO('sqlite:' . $file);
$db->exec('PRAGMA busy_timeout=3000');
$db->exec('PRAGMA secure_delete=ON');

if ($command === 'purge') {
    $requests = $db->exec('DELETE FROM requests WHERE created < ' . (time() - 14 * 86400));
    $deliveries = $db->exec('DELETE FROM deliveries WHERE created < ' . (time() - 90 * 86400));
    echo "Removed $requests requests and $deliveries delivery records.\n";
} elseif ($command === 'status') {
    foreach ($db->query('SELECT * FROM deliveries ORDER BY created DESC, rowid DESC LIMIT 40', PDO::FETCH_ASSOC) as $row) {
        echo date('Y-m-d H:i', (int) $row['created']), "  {$row['reference']}  ", str_pad($row['recipient'], 8),
            $row['accepted'] ? 'queued by host' : 'FAILED ' . $row['error'], "\n";
    }
} else {
    foreach ($db->query('SELECT * FROM requests ORDER BY created DESC', PDO::FETCH_ASSOC) as $row) {
        echo date('Y-m-d H:i', (int) $row['created']), "  {$row['reference']}\n";
        foreach (['name', 'email', 'phone', 'town', 'preferred'] as $key) {
            echo "  $key: {$row[$key]}\n";
        }
    }
}
