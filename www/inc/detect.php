<?php
/**
 * Show Network Setup - shared detection helpers.
 *
 * Read-only. Talks to FPP's own local REST API over the loopback interface,
 * feature-detects the endpoints the wizard needs, works out which interface
 * the operator is connected through, and classifies the current state
 * (greenfield vs. an existing Show Network). Both the landing page
 * (index.php) and the wizard (wizard.php) include this so they agree on the
 * device's state.
 */

if (!defined('SNS_API')) {
    define('SNS_API', 'http://127.0.0.1/api');
}

/** GET a local API path. Returns [httpcode, decoded-json-or-null, raw]. */
function sns_api_get($path) {
    $ch = curl_init(SNS_API . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = ($raw === false) ? null : json_decode($raw, true);
    return [$code, $json, $raw];
}

/** Does an endpoint exist on this FPP build? (2xx/3xx = yes, 404 = too old.) */
function sns_endpoint_exists($path) {
    [$code, , ] = sns_api_get($path);
    return $code >= 200 && $code < 400;
}

/** True if $ip is inside the network defined by $base/$prefixlen. */
function sns_ip_in_subnet($ip, $base, $prefixlen) {
    $ipL   = ip2long($ip);
    $baseL = ip2long($base);
    if ($ipL === false || $baseL === false || $prefixlen < 0 || $prefixlen > 32) {
        return false;
    }
    if ($prefixlen === 0) return true;
    $mask = -1 << (32 - $prefixlen);
    return (($ipL & $mask) === ($baseL & $mask));
}

/** First IPv4 "addr/prefix" string for an interface record, or "-". */
function sns_first_ipv4($if) {
    if (empty($if["addr_info"])) return "-";
    foreach ($if["addr_info"] as $a) {
        if (($a["family"] ?? "") === "inet") {
            return $a["local"] . "/" . ($a["prefixlen"] ?? "?");
        }
    }
    return "-";
}

/** The bare first IPv4 (no prefix) for an interface record, or null. */
function sns_first_ipv4_bare($if) {
    if (empty($if["addr_info"])) return null;
    foreach ($if["addr_info"] as $a) {
        if (($a["family"] ?? "") === "inet") return $a["local"];
    }
    return null;
}

/**
 * Recommend a private Show Network subnet that will not collide with the
 * operator's home LAN. We live in the 172.16.0.0/12 block because consumer
 * routers almost never use it (they cluster in 192.168.x and 10.x). The
 * player is always .1 of whatever /24 we pick.
 *
 * Returns an ordered list of candidates; the first is the recommendation.
 * Each: ['address'=>player ip, 'network'=>net base, 'netmask', 'prefix', 'label'].
 */
function sns_recommend_subnets($homeBareIp) {
    // Candidate /24s, in preference order. 172.16.x first (least-collision),
    // then a couple of friendly fallbacks well clear of the common defaults.
    $cands = [
        ['net' => '172.16.1.0',   'label' => 'Recommended'],
        ['net' => '172.16.2.0',   'label' => 'Alternate'],
        ['net' => '172.16.10.0',  'label' => 'Alternate'],
        ['net' => '172.31.1.0',   'label' => 'Alternate'],
        ['net' => '10.77.0.0',    'label' => 'Alternate'],
        ['net' => '192.168.149.0','label' => 'Alternate'],
    ];
    $out = [];
    foreach ($cands as $c) {
        // Skip a candidate whose /24 contains the home address (would collide).
        if ($homeBareIp && sns_ip_in_subnet($homeBareIp, $c['net'], 24)) {
            continue;
        }
        $base = substr($c['net'], 0, strrpos($c['net'], '.'));
        $out[] = [
            'address' => $base . '.1',
            'network' => $c['net'],
            'netmask' => '255.255.255.0',
            'prefix'  => 24,
            'label'   => $c['label'],
        ];
    }
    // Re-label the surviving first entry as the recommendation.
    if (!empty($out)) $out[0]['label'] = 'Recommended';
    return $out;
}

/**
 * Inspect the device and return everything the UI needs as a plain array.
 */
function sns_detect() {
    [$sysCode, $sysInfo, ] = sns_api_get("/system/info");
    $fppMajor = is_array($sysInfo) && isset($sysInfo["majorVersion"]) ? (int) $sysInfo["majorVersion"] : 0;
    $fppVer   = is_array($sysInfo) && isset($sysInfo["Version"]) ? $sysInfo["Version"] : "unknown";
    $hostName = is_array($sysInfo) && isset($sysInfo["HostName"]) ? $sysInfo["HostName"] : "fpp";

    [$ifCode, $interfaces, ] = sns_api_get("/network/interface");
    if (!is_array($interfaces)) $interfaces = [];

    [$pxCode, $proxies, ] = sns_api_get("/proxies");
    if (!is_array($proxies)) $proxies = [];

    $features = [
        "network/interface"   => ($ifCode >= 200 && $ifCode < 400),
        "proxies"             => ($pxCode >= 200 && $pxCode < 400),
        "network/wifi/status" => sns_endpoint_exists("/network/wifi/status/wlan0"),
        "network/gateway"     => sns_endpoint_exists("/network/gateway"),
    ];
    $ready = $features["network/interface"] && $features["proxies"]
          && $features["network/wifi/status"] && $features["network/gateway"]
          && $fppMajor >= 10;

    // Index interfaces by name, and work out which one is serving this request.
    //
    // The precise signal is the *local* address the request landed on
    // (SERVER_ADDR) matched to an interface's own IP: that is exactly the NIC
    // the TCP connection terminated on. A client-subnet match (REMOTE_ADDR)
    // is only a fallback, and it is ambiguous while two NICs share one subnet
    // (the common pre-Show-Network state, where eth0 and wlan0 are both DHCP
    // on the home LAN) -- there we stay neutral (null) rather than guess, so
    // the wizard uses its "confirm before the risky step" path instead of
    // showing a wrong lockout warning.
    $byName = [];
    $serverAddr = $_SERVER["SERVER_ADDR"] ?? "";
    $client = $_SERVER["REMOTE_ADDR"] ?? "";
    $exactMatch = null;
    $subnetMatches = [];
    foreach ($interfaces as $if) {
        if (!isset($if["ifname"])) continue;
        $byName[$if["ifname"]] = $if;
        if (empty($if["addr_info"])) continue;
        foreach ($if["addr_info"] as $a) {
            if (($a["family"] ?? "") !== "inet") continue;
            if ($serverAddr !== "" && $a["local"] === $serverAddr) {
                $exactMatch = $if["ifname"];
            }
            if ($client !== "" && sns_ip_in_subnet($client, $a["local"], (int)($a["prefixlen"] ?? 0))) {
                $subnetMatches[$if["ifname"]] = true;
            }
        }
    }
    if ($exactMatch !== null) {
        $servingIface = $exactMatch;              // precise
    } else if (count($subnetMatches) === 1) {
        $servingIface = array_key_first($subnetMatches); // one candidate only
    } else {
        $servingIface = null;                     // unknown / ambiguous
    }

    // wlan0 saved config (inlined in the list on FPP 10.x).
    $wlan0 = $byName["wlan0"] ?? null;
    $wlan0cfg = is_array($wlan0) && isset($wlan0["config"]) ? $wlan0["config"] : [];
    $homeBareIp = $wlan0 ? sns_first_ipv4_bare($wlan0) : null;

    // eth0 saved config. The single-interface GET returns {status,CurrentAddress,
    // CurrentNetmask} with no PROTO when there is no saved config file.
    [, $eth0cfg, ] = sns_api_get("/network/interface/eth0");
    if (!is_array($eth0cfg)) $eth0cfg = [];
    $eth0 = $byName["eth0"] ?? null;
    $eth0InlineCfg = is_array($eth0) && isset($eth0["config"]) ? $eth0["config"] : [];

    $eth0Static  = (($eth0cfg["PROTO"] ?? ($eth0InlineCfg["PROTO"] ?? "")) === "static");
    $eth0DHCPsrv = (($eth0cfg["DHCPSERVER"] ?? ($eth0InlineCfg["DHCPSERVER"] ?? "0")) == "1");
    // A show network is "eth0 is static" regardless of whether the DHCP server
    // is on -- static-addressing setups (no DHCP server) are a first-class mode,
    // so keying edit-mode on DHCPSERVER would wrongly read them as greenfield.
    $showConfigured = $eth0Static;
    $mode = $showConfigured ? "edit" : "greenfield";

    return [
        "fppMajor"      => $fppMajor,
        "fppVer"        => $fppVer,
        "hostName"      => $hostName,
        "features"      => $features,
        "ready"         => $ready,
        "interfaces"    => $byName,
        "servingIface"  => $servingIface,
        "client"        => $client,
        "wlan0cfg"      => $wlan0cfg,
        "homeBareIp"    => $homeBareIp,
        "eth0cfg"       => $eth0cfg,
        "eth0InlineCfg" => $eth0InlineCfg,
        "showConfigured"=> $showConfigured,
        "mode"          => $mode,
        "proxies"       => $proxies,
        "recommend"     => sns_recommend_subnets($homeBareIp),
    ];
}
