<?php
/**
 * Show Network Setup - Step 1: Detect & Classify (read-only).
 *
 * This page makes NO changes. It inspects the device through FPP's own local
 * REST API, feature-detects the endpoints the full wizard needs, works out
 * which interface you are connected through, and classifies the current state
 * (greenfield vs. an existing Show Network). The mutating steps are built on
 * top of this foundation.
 *
 * See docs/DESIGN.md for the full plan.
 */

$API = "http://127.0.0.1/api";

/** GET a local API path. Returns [httpcode, decoded-json-or-null, raw]. */
function api_get($path) {
    global $API;
    $ch = curl_init($API . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = ($raw === false) ? null : json_decode($raw, true);
    return [$code, $json, $raw];
}

/** Does an endpoint exist on this FPP build? (200 = yes, 404 = too old.) */
function endpoint_exists($path) {
    [$code, , ] = api_get($path);
    return $code >= 200 && $code < 400;
}

/** True if $ip is inside the network defined by $base/$prefixlen. */
function ip_in_subnet($ip, $base, $prefixlen) {
    $ipL   = ip2long($ip);
    $baseL = ip2long($base);
    if ($ipL === false || $baseL === false || $prefixlen < 0 || $prefixlen > 32) {
        return false;
    }
    if ($prefixlen === 0) return true;
    $mask = -1 << (32 - $prefixlen);
    return (($ipL & $mask) === ($baseL & $mask));
}

// ---- Gather state ---------------------------------------------------------

[$sysCode, $sysInfo, ] = api_get("/system/info");
$fppMajor = is_array($sysInfo) && isset($sysInfo["majorVersion"]) ? (int) $sysInfo["majorVersion"] : 0;
$fppVer   = is_array($sysInfo) && isset($sysInfo["Version"]) ? $sysInfo["Version"] : "unknown";

[$ifCode, $interfaces, ] = api_get("/network/interface");
if (!is_array($interfaces)) $interfaces = [];

[$pxCode, $proxies, ] = api_get("/proxies");
if (!is_array($proxies)) $proxies = [];

// Feature-detect the endpoints the full flow depends on (see DESIGN §9.6).
$features = [
    "network/interface"      => ($ifCode >= 200 && $ifCode < 400),
    "proxies"                => ($pxCode >= 200 && $pxCode < 400),
    "network/wifi/status"    => endpoint_exists("/network/wifi/status/wlan0"),
    "network/gateway"        => endpoint_exists("/network/gateway"),
];
$ready = $features["network/interface"] && $features["proxies"]
      && $features["network/wifi/status"] && $features["network/gateway"]
      && $fppMajor >= 10;

// Index interfaces by name and find the one serving this request.
$byName = [];
$servingIface = null;
$client = isset($_SERVER["REMOTE_ADDR"]) ? $_SERVER["REMOTE_ADDR"] : "";
foreach ($interfaces as $if) {
    if (!isset($if["ifname"])) continue;
    $byName[$if["ifname"]] = $if;
    if ($client !== "" && !empty($if["addr_info"])) {
        foreach ($if["addr_info"] as $a) {
            if (($a["family"] ?? "") === "inet"
                && ip_in_subnet($client, $a["local"], (int)($a["prefixlen"] ?? 0))) {
                $servingIface = $if["ifname"];
            }
        }
    }
}

// Per-interface saved config for eth0 (the list endpoint only inlines wlan config).
[, $eth0cfg, ] = api_get("/network/interface/eth0");
if (!is_array($eth0cfg)) $eth0cfg = [];

$eth0Static  = (($eth0cfg["PROTO"] ?? "") === "static");
$eth0DHCPsrv = (($eth0cfg["DHCPSERVER"] ?? "0") == "1");
$showNetworkConfigured = $eth0Static && $eth0DHCPsrv;
$mode = $showNetworkConfigured ? "edit" : "greenfield";

/** First IPv4 address string for an interface, or "-". */
function first_ipv4($if) {
    if (empty($if["addr_info"])) return "-";
    foreach ($if["addr_info"] as $a) {
        if (($a["family"] ?? "") === "inet") return $a["local"] . "/" . ($a["prefixlen"] ?? "?");
    }
    return "-";
}
?>
<div id="global" class="container-fluid">

  <div class="row">
    <div class="col-md-12">
      <h2>Show Network Setup</h2>
      <p class="text-muted">
        A guided, recoverable way to put your show controllers on their own private
        wired network behind this player. This first screen only <b>looks</b> at your
        device &mdash; it changes nothing.
      </p>
    </div>
  </div>

  <!-- Compatibility -->
  <div class="row">
    <div class="col-md-12">
      <div class="backdrop" style="padding:12px 16px;border-radius:8px;margin-bottom:16px;">
        <h3 style="margin-top:0;">Compatibility</h3>
        <p>FPP version detected: <b><?= htmlspecialchars($fppVer) ?></b></p>
        <table class="table table-sm" style="max-width:640px;">
          <thead><tr><th>Capability</th><th>Status</th></tr></thead>
          <tbody>
            <?php
            $rows = [
                "FPP 10.x or newer"                  => $fppMajor >= 10,
                "Network interface API"              => $features["network/interface"],
                "Proxy API"                          => $features["proxies"],
                "WiFi status / diagnostics API"      => $features["network/wifi/status"],
                "Gateway API"                        => $features["network/gateway"],
            ];
            foreach ($rows as $label => $ok): ?>
              <tr>
                <td><?= htmlspecialchars($label) ?></td>
                <td><?= $ok
                        ? '<span style="color:#2e9e3f;">&#10003; available</span>'
                        : '<span style="color:#c0392b;">&#10007; missing</span>' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (!$ready): ?>
          <p style="color:#c0392b;"><b>This FPP build is missing capabilities the wizard needs.</b>
             Show Network Setup targets FPP 10.x and newer. Please update FPP, then reopen this page.</p>
        <?php else: ?>
          <p style="color:#2e9e3f;"><b>This device has everything the wizard needs.</b></p>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Current network snapshot -->
  <div class="row">
    <div class="col-md-12">
      <div class="backdrop" style="padding:12px 16px;border-radius:8px;margin-bottom:16px;">
        <h3 style="margin-top:0;">Current network</h3>
        <table class="table table-sm">
          <thead>
            <tr><th>Interface</th><th>Address</th><th>Role (detected)</th><th>You are here</th></tr>
          </thead>
          <tbody>
            <?php if (empty($byName)): ?>
              <tr><td colspan="4" class="text-muted">Could not read interfaces from the API.</td></tr>
            <?php else: foreach ($byName as $name => $if):
              $role = "-";
              if ($name === "wlan0") $role = "Home WiFi (operator access)";
              else if ($name === "eth0") $role = $showNetworkConfigured ? "Show Network (private, static)" : "Not yet a Show Network";
              else if (strpos($name, "wl") === 0) $role = "Wireless";
              else if (strpos($name, "eth") === 0 || strpos($name, "en") === 0) $role = "Wired";
            ?>
              <tr>
                <td><code><?= htmlspecialchars($name) ?></code></td>
                <td><code><?= htmlspecialchars(first_ipv4($if)) ?></code></td>
                <td><?= htmlspecialchars($role) ?></td>
                <td><?= ($servingIface === $name)
                        ? '<b style="color:#2e73c0;">&#9679; this connection</b>' : '' ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
        <?php if ($servingIface !== null): ?>
          <p class="text-muted">You reached this page over <code><?= htmlspecialchars($servingIface) ?></code>.
             The wizard will sequence changes so it never cuts the connection you are using.</p>
        <?php else: ?>
          <p class="text-muted">Could not match your address (<code><?= htmlspecialchars($client) ?></code>)
             to an interface &mdash; the wizard will ask you to confirm before the step that could disconnect you.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Detected mode -->
  <div class="row">
    <div class="col-md-12">
      <div class="backdrop" style="padding:12px 16px;border-radius:8px;margin-bottom:16px;">
        <h3 style="margin-top:0;">What the wizard will do</h3>
        <?php if ($mode === "edit"): ?>
          <p><b>An existing Show Network was detected</b> on <code>eth0</code>
             (static <code><?= htmlspecialchars($eth0cfg["ADDRESS"] ?? "?") ?></code>, DHCP server on).
             The wizard will open in <b>edit mode</b> so you can change one thing without rebuilding it.</p>
          <p>Registered controllers (proxies): <b><?= count($proxies) ?></b></p>
        <?php else: ?>
          <p><b>No Show Network is configured yet.</b> The wizard will open in
             <b>first-run mode</b> and walk you through standing one up:</p>
        <?php endif; ?>
        <ol>
          <li>Join your home WiFi on <code>wlan0</code> (with an optional phone-hotspot backup).</li>
          <li>Create the private show subnet on <code>eth0</code> (static + DHCP server + forwarding).</li>
          <li>Apply the changes safely (confirm-or-revert on the WiFi step).</li>
          <li>Discover and register your show controllers.</li>
          <li>Validate everything, then print your <b>Show Network card</b> (rescue address, backup SSID, etc.).</li>
        </ol>
        <button class="buttons btn-primary" disabled title="Coming in the next build">
          Start the wizard &rarr;
        </button>
        <span class="text-muted" style="margin-left:10px;">(Steps 2&ndash;5 are under construction.)</span>
      </div>
    </div>
  </div>

</div>
