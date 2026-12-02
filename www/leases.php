<?php
/**
 * Show Network Setup - DHCP lease reader (read-only helper).
 *
 * Returns the DHCP leases the player has handed out on the show interface,
 * so the wizard's "Controllers" step can show devices that appeared on the
 * show switch. This mirrors how FPP core reads leases (networkctl status),
 * runs in the same web context core's own proxy code does, and changes
 * nothing. If the lease list can't be read, the wizard falls back to
 * manual entry.
 *
 * GET ...&page=www/leases.php[&iface=eth0]  ->  {ok, iface, leases:[ip,...]}
 */

header('Content-Type: application/json');

$iface = isset($_GET['iface']) ? $_GET['iface'] : 'eth0';
// Accept only a plain interface token (wlan0, eth0, eth1, usb0 ...).
if (!preg_match('/^[a-z]{2,5}[0-9]{0,2}$/', $iface)) {
    echo json_encode(['ok' => false, 'iface' => $iface, 'leases' => [], 'error' => 'bad interface']);
    exit;
}

$leases = [];
$ok = false;

if (function_exists('shell_exec')) {
    $out = @shell_exec('networkctl --no-legend -l -n 0 status ' . escapeshellarg($iface) . ' 2>/dev/null');
    if ($out !== null && $out !== '') {
        $ok = true;
        $lines = explode("\n", trim($out));
        $inLeases = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if (!$inLeases && strpos($line, 'Offered DHCP leases') === 0) {
                $inLeases = true;
                $line = trim(substr($line, strlen('Offered DHCP leases')));
                $line = ltrim($line, ": \t");
            }
            if ($inLeases) {
                $pos = strpos($line, '(to ');
                if ($pos === false) {
                    // A line without "(to ..." ends the lease block, unless it is
                    // the header remnant we already consumed.
                    if ($line === '') continue;
                    $inLeases = false;
                } else {
                    $ip = trim(substr($line, 0, $pos));
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                        $leases[] = $ip;
                    }
                }
            }
        }
    }
}

$leases = array_values(array_unique($leases));
echo json_encode(['ok' => $ok, 'iface' => $iface, 'leases' => $leases]);
