<?php
/**
 * Show Network Setup - reachability check (read-only helper).
 *
 * Pings a single IPv4 address from the player and reports whether it answered
 * and how fast. Used by the Controllers step to show a red/amber/green status
 * for each registered controller. Changes nothing.
 *
 * GET ...&page=www/ping.php&ip=172.16.1.100&nopage=1  ->  {ok, ip, alive, ms}
 */

header('Content-Type: application/json');

$ip = isset($_GET['ip']) ? $_GET['ip'] : '';
if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    echo json_encode(['ok' => false, 'ip' => $ip, 'alive' => false, 'ms' => null, 'error' => 'bad ip']);
    exit;
}

$alive = false;
$ms = null;

if (function_exists('shell_exec')) {
    // -c 1 one probe, -W 1 one-second timeout, -n no reverse-DNS. The IP is
    // already validated as IPv4; escapeshellarg is belt-and-suspenders.
    $out = @shell_exec('ping -c 1 -W 1 -n ' . escapeshellarg($ip) . ' 2>/dev/null');
    if ($out) {
        if (preg_match('/time[=<]\s*([0-9.]+)\s*ms/i', $out, $m)) {
            $alive = true;
            $ms = (float) $m[1];
        } elseif (strpos($out, '1 received') !== false || strpos($out, ' 0% packet loss') !== false) {
            $alive = true;
        }
    }
}

echo json_encode(['ok' => true, 'ip' => $ip, 'alive' => $alive, 'ms' => $ms]);
