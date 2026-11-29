#!/usr/bin/env php
<?php
// ==============================================================================
// Monthly SQLite Archive Utility (archive_month.php)
// hotletter.band / addr.bar Federated Correspondence Suite
// ==============================================================================
// Exports a month (YYYY-MM) of incoming_messages into a standalone read-only
// SQLite database (<db_dir>/archives/contact_<domain>_<YYYY-MM>.sqlite),
// registers it in archive_databases, and prunes archived rows from the active DB.
// Supports CLI execution only (web server access is forbidden).
// ==============================================================================

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("403 Forbidden: archive_month is a command-line utility and cannot be accessed from the web server.\n");
}

// Parse CLI arguments first so -D/--domain can guide config lookup
$args = array_slice($argv, 1);
$cli_domain = '';
$cli_month = '';
$keep_active = false;
$list_only = false;
$auto_previous = false;

for ($i = 0; $i < count($args); $i++) {
    $a = $args[$i];
    if ($a === '-h' || $a === '--help') {
        echo "Usage: " . basename($argv[0]) . " [OPTIONS]\n\n";
        echo "Creates a standalone read-only SQLite archive database for a given month.\n\n";
        echo "Options:\n";
        echo "  -D, --domain <domain>   Target domain name\n";
        echo "  -m, --month <YYYY-MM>   Month to archive (e.g. 2026-10)\n";
        echo "      --auto-previous     Archive the previous calendar month (for monthly cron)\n";
        echo "      --keep-active       Copy to archive DB without deleting from active DB\n";
        echo "  -l, --list              List available monthly archives and active months\n";
        echo "  -h, --help              Show this help message\n";
        exit(0);
    } elseif ($a === '-D' || $a === '--domain') {
        $cli_domain = strtolower(trim($args[++$i] ?? ''));
    } elseif ($a === '-m' || $a === '--month') {
        $cli_month = trim($args[++$i] ?? '');
    } elseif ($a === '--keep-active') {
        $keep_active = true;
    } elseif ($a === '-l' || $a === '--list') {
        $list_only = true;
    } elseif ($a === '--auto-previous') {
        $auto_previous = true;
    }
}

$db_file = null;
$cli_target_domain = $cli_domain ?: (getenv('DOMAIN') ?: (getenv('TARGET_DOMAIN') ?: ''));
$config_candidates = [
    $cli_target_domain ? "/etc/tricurse/{$cli_target_domain}/contact.conf" : '',
    $cli_target_domain ? "/etc/tricurse/{$cli_target_domain}.conf" : '',
    '/etc/tricurse/contact.conf',
    '/etc/contact.conf'
];
foreach ($config_candidates as $cfg) {
    if ($cfg !== '' && file_exists($cfg)) {
        @include $cfg;
        if (!empty($webroot) && file_exists($webroot . '/db.php')) {
            $db_file = $webroot . '/db.php';
            break;
        }
    }
}

if (!$db_file || !file_exists($db_file)) {
    $search_paths = [
        getenv('DB_PHP') ?: '',
        getenv('WEBROOT') ? rtrim(getenv('WEBROOT'), '/\\') . '/db.php' : '',
        __DIR__ . '/db.php',
        __DIR__ . '/../db.php',
        '/var/www/html/contact/db.php',
        '/addr.bar/tricurse/contact/db.php'
    ];
    foreach ($search_paths as $p) {
        if ($p !== '' && file_exists($p)) {
            $db_file = $p;
            break;
        }
    }
}

if (!$db_file || !file_exists($db_file)) {
    fwrite(STDERR, "Error: db.php database configuration file not found.\n");
    exit(1);
}

require_once $db_file;

$pdo = function_exists('get_db') ? get_db() : ($GLOBALS['pdo'] ?? null);
if (!$pdo) {
    fwrite(STDERR, "Error: Unable to connect to SQLite database.\n");
    exit(1);
}

$resolved_domain = $cli_target_domain ?: (function_exists('get_current_domain') ? get_current_domain() : 'localhost');

if ($list_only) {
    $archives = get_available_archive_databases($pdo, $resolved_domain);
    $active_months = get_active_archivable_months($pdo, $resolved_domain);
    echo "Domain: {$resolved_domain}\n";
    echo "Available Read-Only Monthly Archives:\n";
    if (empty($archives)) {
        echo "  (none)\n";
    } else {
        foreach ($archives as $ar) {
            echo "  - {$ar['archive_month']} | {$ar['message_count']} msgs | {$ar['file_path']}\n";
        }
    }
    echo "Active Database Months:\n";
    if (empty($active_months)) {
        echo "  (none)\n";
    } else {
        foreach ($active_months as $am) {
            echo "  - {$am['ym']} ({$am['msg_count']} msgs)\n";
        }
    }
    exit(0);
}

if ($auto_previous) {
    $cli_month = date('Y-m', strtotime('first day of last month'));
}

if ($cli_month === '' || !preg_match('/^\d{4}-\d{2}$/', $cli_month)) {
    fwrite(STDERR, "Error: Specify -m YYYY-MM or --auto-previous (or -l to list).\n");
    exit(1);
}

$res = archive_month_to_sqlite($pdo, $resolved_domain, $cli_month, !$keep_active);
if (empty($res['success'])) {
    fwrite(STDERR, "Archive failed: " . ($res['error'] ?? 'Unknown error') . "\n");
    exit(1);
}

echo "Archived {$res['message_count']} message(s) for {$resolved_domain} ({$res['archive_month']})\n";
echo "File: {$res['file_path']}\n";
echo "Pruned from active DB: " . ($res['pruned'] ? 'yes' : 'no') . "\n";
exit(0);
