<?php
/**
 * Show Network Setup - mDNS reflector control.
 *
 * The mDNS reflector (Avahi) relays .local name resolution between the home
 * (wlan0) and show (eth0) segments, so names resolve from either side even
 * though the show subnet is otherwise isolated. FPP core does not manage this
 * setting, so the plugin toggles it directly in /etc/avahi/avahi-daemon.conf
 * and restarts avahi. The PHP web user is `fpp`, which has passwordless sudo
 * (the same mechanism core uses for privileged work, e.g. network apply).
 *
 * The write is tightly bounded: a fixed file, and the value is a literal
 * "yes"/"no" chosen by this code from a validated action -- no user-supplied
 * text ever enters the command.
 *
 *   GET ...&page=www/mdns.php&nopage=1                  -> {ok, enabled}
 *   GET ...&page=www/mdns.php&action=enable&nopage=1    -> {ok, enabled}
 *   GET ...&page=www/mdns.php&action=disable&nopage=1   -> {ok, enabled}
 */

header('Content-Type: application/json');

const SNS_AVAHI_CONF = '/etc/avahi/avahi-daemon.conf';

/** Current reflector state: true if an active (uncommented) enable-reflector=yes line exists. */
function sns_reflector_enabled() {
    $txt = @file_get_contents(SNS_AVAHI_CONF);
    if ($txt === false) return null;
    return (bool) preg_match('/^\s*enable-reflector\s*=\s*yes\b/mi', $txt);
}

$action = isset($_GET['action']) ? $_GET['action'] : 'status';

if ($action === 'status') {
    echo json_encode(['ok' => true, 'enabled' => sns_reflector_enabled()]);
    exit;
}

if ($action !== 'enable' && $action !== 'disable') {
    echo json_encode(['ok' => false, 'error' => 'bad action', 'enabled' => sns_reflector_enabled()]);
    exit;
}

$val = ($action === 'enable') ? 'yes' : 'no';

// Replace the existing enable-reflector line (commented or not) in place, so
// the directive stays under the [reflector] section avahi ships it in. The
// value is a literal; only the fixed conf path is an argument.
$sed = "sudo /usr/bin/sed -i -E 's/^[[:space:]]*#?[[:space:]]*enable-reflector[[:space:]]*=.*/enable-reflector=" . $val . "/' " . escapeshellarg(SNS_AVAHI_CONF);
exec($sed . ' 2>&1', $o1, $rc1);
exec('sudo /usr/bin/systemctl restart avahi-daemon 2>&1', $o2, $rc2);

$now = sns_reflector_enabled();
$want = ($val === 'yes');
echo json_encode([
    'ok'      => ($rc1 === 0 && $rc2 === 0 && $now === $want),
    'enabled' => $now,
]);
