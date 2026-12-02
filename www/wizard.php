<?php
/**
 * Show Network Setup - the wizard (Steps 2-5).
 *
 * This page renders a self-contained, JavaScript-driven wizard. All network
 * changes are made from the browser against FPP core's own REST API
 * (same-origin /api/...). The page itself writes nothing; it only seeds the
 * UI with the device state detected server-side (inc/detect.php).
 *
 * Safety model (grounded in www/api/controllers/network.php):
 *   - network_set_interface() rewrites config/interface.<name> from scratch on
 *     every POST, and the API never returns the saved PSK. So we NEVER rewrite
 *     wlan0 unless the operator has (re)entered credentials - otherwise we would
 *     blank the WiFi password and lock the device off its home network.
 *   - apply (fppinit setupNetwork) has no serving-interface guard, so we apply
 *     eth0 (the show side) while the operator stays connected over wlan0, and we
 *     only touch the serving interface behind an explicit confirmation.
 */

require_once __DIR__ . "/inc/detect.php";
$S = sns_detect();

// If the build isn't capable, bounce back to the landing page's explanation.
if (!$S["ready"]) {
    echo '<div class="container-fluid"><div class="backdrop" style="padding:16px;margin-top:16px;border-radius:8px;">'
       . '<h3>Show Network Setup</h3><p style="color:#c0392b;"><b>This FPP build is missing capabilities the wizard needs.</b></p>'
       . '<p><a class="buttons" href="plugin.php?plugin=fpp-ShowNetworkSetup&page=www/index.php">&larr; Back</a></p>'
       . '</div></div>';
    return;
}

// Current global DNS (config/dns). Core emits this to the show DHCP server
// (EmitDNS) only when DNS1 is set, so it's also the lever for "DNS on the
// show network". {"status":"Not Configured"} means unset.
[, $dnsNow, ] = sns_api_get("/network/dns");
$dnsConfigured = is_array($dnsNow) && !empty($dnsNow["DNS1"]);

// Current mDNS reflector state (read-only; the conf is world-readable).
$mdnsReflector = false;
$avahiConf = @file_get_contents("/etc/avahi/avahi-daemon.conf");
if ($avahiConf !== false && preg_match('/^\s*enable-reflector\s*=\s*yes\b/mi', $avahiConf)) {
    $mdnsReflector = true;
}

// Current eth0 saved values, so edit-mode re-runs pre-select what's there.
$eth0DhcpOn = (($S["eth0cfg"]["DHCPSERVER"] ?? ($S["eth0InlineCfg"]["DHCPSERVER"] ?? "0")) == "1");

// Seed data for the client. Note: wlan0 config carries SSID but NOT the PSK
// (the API only exposes PSKSet). Nothing sensitive is placed here.
$seed = [
    "host"        => $S["hostName"],
    "mode"        => $S["mode"],
    "serving"     => $S["servingIface"],
    "wlan0"       => [
        "ssid"       => $S["wlan0cfg"]["SSID"] ?? "",
        "pskSet"     => !empty($S["wlan0cfg"]["PSKSet"]),
        "backupSsid" => $S["wlan0cfg"]["BACKUPSSID"] ?? "",
        "backupSet"  => !empty($S["wlan0cfg"]["BACKUPPSKSet"]),
    ],
    "eth0"        => [
        "address" => $S["eth0cfg"]["CurrentAddress"] ?? ($S["eth0InlineCfg"]["ADDRESS"] ?? ""),
    ],
    "recommend"   => $S["recommend"],
    "proxyCount"  => count($S["proxies"]),
    "dns"         => [
        "configured" => $dnsConfigured,
        "dns1"       => $dnsConfigured ? $dnsNow["DNS1"] : "",
        "dns2"       => ($dnsConfigured && !empty($dnsNow["DNS2"])) ? $dnsNow["DNS2"] : "",
    ],
    "mdns"        => [ "reflector" => $mdnsReflector ],
    "eth0DhcpOn"  => $eth0DhcpOn,
    "pageBase"    => "plugin.php?plugin=fpp-ShowNetworkSetup&page=www/",
];
?>
<style>
#snsWizard { max-width: 860px; margin: 8px auto; }
#snsWizard h2 { margin-top: 0; }
#snsWizard .sns-steps { display:flex; gap:6px; flex-wrap:wrap; margin:12px 0 20px; padding:0; list-style:none; }
#snsWizard .sns-steps li { flex:1 1 0; min-width:120px; text-align:center; padding:8px 6px; border-radius:6px;
    background:rgba(127,127,127,.15); font-size:.86em; opacity:.6; }
#snsWizard .sns-steps li.active { opacity:1; background:#2e73c0; color:#fff; font-weight:600; }
#snsWizard .sns-steps li.done { opacity:1; background:rgba(46,158,63,.25); }
#snsWizard .sns-card { padding:18px 20px; border-radius:8px; margin-bottom:16px; }
#snsWizard .sns-card h3 { margin-top:0; }
#snsWizard label.sns-field { display:block; margin:12px 0 4px; font-weight:600; }
#snsWizard input[type=text], #snsWizard input[type=password], #snsWizard select {
    width:100%; max-width:420px; padding:6px 8px; border-radius:5px; border:1px solid rgba(127,127,127,.5);
    background:rgba(127,127,127,.08); color:inherit; }
#snsWizard .sns-opt { display:block; padding:10px 12px; border:1px solid rgba(127,127,127,.35); border-radius:6px;
    margin:8px 0; cursor:pointer; }
#snsWizard .sns-opt.sel { border-color:#2e73c0; background:rgba(46,115,192,.10); }
#snsWizard .sns-opt .sns-sub { display:block; font-weight:400; font-size:.88em; opacity:.8; margin-top:2px; }
#snsWizard .sns-nav { display:flex; justify-content:space-between; margin-top:18px; }
#snsWizard .sns-warn { background:rgba(192,57,43,.12); border:1px solid rgba(192,57,43,.4); padding:10px 12px;
    border-radius:6px; margin:12px 0; }
#snsWizard .sns-note { background:rgba(46,115,192,.10); border:1px solid rgba(46,115,192,.35); padding:10px 12px;
    border-radius:6px; margin:12px 0; }
#snsWizard .sns-ok { color:#2e9e3f; } #snsWizard .sns-bad { color:#c0392b; }
#snsWizard .sns-log { font-family:monospace; font-size:.85em; white-space:pre-wrap; background:rgba(0,0,0,.25);
    color:#d7e6ff; padding:10px 12px; border-radius:6px; max-height:240px; overflow:auto; }
#snsWizard table.sns-tbl { width:100%; border-collapse:collapse; margin-top:8px; }
#snsWizard table.sns-tbl th, #snsWizard table.sns-tbl td { text-align:left; padding:6px 8px;
    border-bottom:1px solid rgba(127,127,127,.25); font-size:.9em; }
#snsWizard .sns-muted { opacity:.75; font-size:.9em; }
#snsWizard .sns-big { font-size:1.15em; }
#snsWizard .sns-dot { display:inline-block; width:12px; height:12px; border-radius:50%; vertical-align:middle;
    margin-right:3px; background:#888; }
#snsWizard .sns-dot.sns-g { background:#2e9e3f; }
#snsWizard .sns-dot.sns-a { background:#e0a800; }
#snsWizard .sns-dot.sns-r { background:#c0392b; }
#snsWizard .sns-dot.sns-u { background:#888; animation:snsPulse 1s infinite; }
@keyframes snsPulse { 0%,100%{opacity:.4;} 50%{opacity:1;} }
/* Printable Show Network card */
#snsCard { border:2px solid #333; border-radius:10px; padding:18px 22px; max-width:520px; background:#fff; color:#111; }
#snsCard h4 { margin:0 0 10px; } #snsCard dl { margin:0; } #snsCard dt { font-weight:700; margin-top:8px; }
#snsCard dd { margin:0 0 2px; font-family:monospace; }
@media print {
  body * { visibility:hidden !important; }
  #snsCard, #snsCard * { visibility:visible !important; }
  #snsCard { position:absolute; left:0; top:0; }
}
</style>

<div id="snsWizard">
  <h2>Show Network Setup</h2>
  <ul class="sns-steps" id="snsSteps">
    <li data-step="wifi">1. Home Wi-Fi</li>
    <li data-step="show">2. Show Network</li>
    <li data-step="apply">3. Apply</li>
    <li data-step="controllers">4. Controllers</li>
    <li data-step="done">5. Done</li>
  </ul>
  <div id="snsBody"></div>
</div>

<script>
(function () {
  "use strict";

  var SEED = <?= json_encode($seed, JSON_UNESCAPED_SLASHES) ?>;
  var API = "/api";
  var STEPS = ["wifi", "show", "apply", "controllers", "done"];

  // ---- state ----
  var st = {
    step: "wifi",
    wifiAction: "keep",            // keep | backup | change
    ssid: SEED.wlan0.ssid || "",
    psk: "",
    wpa3: false, hidden: false,
    backupSsid: SEED.wlan0.backupSsid || "",
    backupPsk: "",
    subnetIdx: 0,                  // index into SEED.recommend
    // How controllers get addresses: static (default) | dhcp | dhcpres
    addrMode: (SEED.mode === "edit" && SEED.eth0DhcpOn) ? "dhcp" : "static",
    dhcpOffset: 100, dhcpPool: 50,
    reservations: [],              // [{mac, ip}] for dhcpres
    // Controller internet access (uplink NAT). Only possible when wlan0 is
    // being (re)written with credentials, so it can't be half-wired.
    internet: false,
    dnsEnabled: (SEED.dns && SEED.dns.configured) || false,
    dns1: (SEED.dns && SEED.dns.dns1) || "1.1.1.1",
    dns2: (SEED.dns && SEED.dns.dns2) || "",
    // mDNS reflector: default on for a fresh setup (requested capability);
    // in edit mode reflect what's already configured.
    mdnsReflect: (SEED.mode === "edit") ? !!(SEED.mdns && SEED.mdns.reflector) : true,
    applied: false,
    scanResults: null
  };

  // ---- tiny helpers ----
  function el(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
    return ({ "&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;" })[c]; }); }

  function api(method, path, body) {
    var opt = { method: method, headers: {} };
    if (body !== undefined) { opt.headers["Content-Type"] = "application/json"; opt.body = JSON.stringify(body); }
    return fetch(API + path, opt).then(function (r) {
      return r.text().then(function (t) {
        var j = null; try { j = t ? JSON.parse(t) : null; } catch (e) {}
        return { ok: r.ok, status: r.status, json: j, raw: t };
      });
    }).catch(function (e) { return { ok: false, status: 0, json: null, raw: String(e) }; });
  }

  function subnet() { return SEED.recommend[st.subnetIdx] || SEED.recommend[0]; }
  function poolStart() { var s = subnet(); return s.network.replace(/\.0$/, "." + st.dhcpOffset); }
  function poolEnd() { var s = subnet(); return s.network.replace(/\.0$/, "." + (st.dhcpOffset + st.dhcpPool - 1)); }

  function stepHeader(active) {
    var ai = STEPS.indexOf(active);
    var lis = el("snsSteps").children;
    for (var i = 0; i < lis.length; i++) {
      lis[i].className = (i < ai ? "done" : (i === ai ? "active" : ""));
    }
  }

  function nav(backLabel, backFn, nextLabel, nextFn, nextDisabled) {
    var h = '<div class="sns-nav">';
    h += backFn ? '<button class="buttons" id="snsBack">' + esc(backLabel) + '</button>' : '<span></span>';
    h += nextFn ? '<button class="buttons btn-primary" id="snsNext"' + (nextDisabled ? " disabled" : "") + '>' + esc(nextLabel) + '</button>' : '<span></span>';
    h += '</div>';
    return { html: h, wire: function () {
      if (backFn) el("snsBack").onclick = backFn;
      if (nextFn) el("snsNext").onclick = nextFn;
    } };
  }

  // ===================================================================
  // STEP 1 (design step 2): Home Wi-Fi on wlan0
  // ===================================================================
  function renderWifi() {
    stepHeader("wifi");
    var w = SEED.wlan0;
    var servingWlan = (SEED.serving === "wlan0");
    var h = '<div class="sns-card backdrop">';
    h += '<h3>Home Wi-Fi (<code>wlan0</code>)</h3>';
    h += '<p class="sns-muted">This is how you reach the player\'s screens. It should stay on your home Wi-Fi by DHCP so a router swap just re-leases an address.</p>';

    if (w.ssid) {
      h += '<p class="sns-big">Currently joined to <b>' + esc(w.ssid) + '</b>' + (w.pskSet ? ' <span class="sns-ok">(password saved)</span>' : '') + '.</p>';
    } else {
      h += '<p class="sns-warn">No Wi-Fi is configured yet on <code>wlan0</code>. Choose <b>Set my Wi-Fi</b> below.</p>';
    }

    // Option: keep
    h += opt("keep", "Keep my current Wi-Fi", "Change nothing on <code>wlan0</code>. Recommended when it\'s already connected.", !w.ssid);
    // Option: backup
    h += opt("backup", "Add a phone-hotspot backup network",
      "Keep your main Wi-Fi and add a fallback SSID (e.g. your phone\'s hotspot) you can switch on to reach the player if home Wi-Fi changes.", false);
    // Option: change
    h += opt("change", (w.ssid ? "Change my main Wi-Fi" : "Set my Wi-Fi"),
      "Join a different network. " + (servingWlan ? "<b>You are connected over Wi-Fi right now - changing it will drop this page until you reconnect on the new network.</b>" : ""), false);

    h += '<div id="snsWifiForm"></div>';
    h += '</div>';

    var n = nav("← Cancel", function () { location.href = SEED.pageBase + "index.php"; }, "Next: Show Network →", function () { go("show"); });
    el("snsBody").innerHTML = h + n.html;

    // wire options
    STEPS; // noop
    ["keep", "backup", "change"].forEach(function (k) {
      var o = el("snsOpt_" + k); if (!o) return;
      o.onclick = function () { st.wifiAction = k; renderWifi(); };
    });
    renderWifiForm();
    n.wire();
    validateWifi();

    function opt(key, title, sub, disabled) {
      var sel = (st.wifiAction === key) ? " sel" : "";
      var dis = disabled ? ' style="opacity:.45;pointer-events:none;"' : "";
      return '<div class="sns-opt' + sel + '" id="snsOpt_' + key + '"' + dis + '>' +
             '<b>' + esc(title) + '</b><span class="sns-sub">' + sub + '</span></div>';
    }
  }

  function renderWifiForm() {
    var f = el("snsWifiForm"); if (!f) return;
    var h = "";
    if (st.wifiAction === "keep") {
      f.innerHTML = '<p class="sns-note">Nothing on <code>wlan0</code> will be changed.</p>';
      return;
    }
    if (st.wifiAction === "change") {
      h += '<label class="sns-field">Network name (SSID)</label>';
      h += '<div style="display:flex;gap:8px;max-width:420px;">' +
           '<input type="text" id="snsSsid" value="' + esc(st.ssid) + '" placeholder="Your home Wi-Fi name">' +
           '<button class="buttons" id="snsScan" type="button">Scan</button></div>';
      h += '<div id="snsScanBox"></div>';
      h += '<label class="sns-field">Wi-Fi password</label>';
      h += '<input type="password" id="snsPsk" value="' + esc(st.psk) + '" placeholder="Network password" autocomplete="off">';
      h += '<label style="font-weight:400;margin-top:8px;display:block;"><input type="checkbox" id="snsWpa3"' + (st.wpa3 ? " checked" : "") + '> This network uses WPA3</label>';
      h += '<label style="font-weight:400;display:block;"><input type="checkbox" id="snsHidden"' + (st.hidden ? " checked" : "") + '> This network is hidden</label>';
    }
    if (st.wifiAction === "backup" || st.wifiAction === "change") {
      if (st.wifiAction === "backup") {
        h += '<div class="sns-note">FPP can’t read back your saved Wi-Fi password, and saving the backup rewrites the whole Wi-Fi config. So to add a backup you’ll re-enter your <b>main</b> Wi-Fi password once below — it’s never shown or sent anywhere off this device.</div>';
        h += '<label class="sns-field">Main Wi-Fi network (SSID)</label>';
        h += '<input type="text" id="snsSsid" value="' + esc(st.ssid) + '">';
        h += '<label class="sns-field">Main Wi-Fi password</label>';
        h += '<input type="password" id="snsPsk" value="' + esc(st.psk) + '" placeholder="Re-enter your home Wi-Fi password" autocomplete="off">';
      }
      h += '<hr style="opacity:.3;margin:16px 0;">';
      h += '<label class="sns-field">Backup network name (SSID)</label>';
      h += '<input type="text" id="snsBssid" value="' + esc(st.backupSsid) + '" placeholder="e.g. your phone’s hotspot">';
      h += '<label class="sns-field">Backup network password</label>';
      h += '<input type="password" id="snsBpsk" value="' + esc(st.backupPsk) + '" placeholder="Backup network password" autocomplete="off">';
    }
    f.innerHTML = h;

    bindVal("snsSsid", "ssid"); bindVal("snsPsk", "psk");
    bindVal("snsBssid", "backupSsid"); bindVal("snsBpsk", "backupPsk");
    bindChk("snsWpa3", "wpa3"); bindChk("snsHidden", "hidden");
    if (el("snsScan")) el("snsScan").onclick = doScan;

    function bindVal(id, key) { var e = el(id); if (e) e.oninput = function () { st[key] = e.value; validateWifi(); }; }
    function bindChk(id, key) { var e = el(id); if (e) e.onchange = function () { st[key] = e.checked; }; }
  }

  function doScan() {
    var box = el("snsScanBox"); box.innerHTML = '<p class="sns-muted">Scanning…</p>';
    api("GET", "/network/wifi/scan/wlan0").then(function (r) {
      var list = Array.isArray(r.json) ? r.json : (r.json && r.json.networks) || [];
      if (!list.length) { box.innerHTML = '<p class="sns-muted">No networks found (or scan unavailable). Type the name above.</p>'; return; }
      // Normalize {ssid|SSID|essid, signal|level}
      var seen = {}, opts = [];
      list.forEach(function (n) {
        var ss = n.ssid || n.SSID || n.essid || n.name; if (!ss || seen[ss]) return; seen[ss] = 1; opts.push(ss);
      });
      var h = '<select id="snsScanSel" style="margin-top:6px;"><option value="">— pick a network —</option>';
      opts.forEach(function (s) { h += '<option value="' + esc(s) + '">' + esc(s) + '</option>'; });
      h += '</select>';
      box.innerHTML = h;
      el("snsScanSel").onchange = function () { if (this.value) { st.ssid = this.value; el("snsSsid").value = this.value; validateWifi(); } };
    });
  }

  function validateWifi() {
    var ok = true;
    if (st.wifiAction === "change") ok = !!(st.ssid && st.psk);
    if (st.wifiAction === "backup") ok = !!(st.ssid && st.psk && st.backupSsid && st.backupPsk);
    if (el("snsNext")) el("snsNext").disabled = !ok;
  }

  // ===================================================================
  // STEP 2 (design step 3): Show Network on eth0
  // ===================================================================
  function renderShow() {
    stepHeader("show");
    var servingEth = (SEED.serving === "eth0");
    var canInternet = (st.wifiAction !== "keep"); // NAT rides on the wlan0 rewrite
    var h = '<div class="sns-card backdrop">';
    h += '<h3>Show Network (<code>eth0</code>)</h3>';
    h += '<p class="sns-muted">Your controllers get their own private wired network behind this player. The player’s address here (<code>.1</code>) is the gateway, the reverse-proxy, and your permanent <b>rescue door</b> — that part is fixed. How the <i>controllers</i> get their addresses is up to you.</p>';

    if (servingEth) {
      h += '<div class="sns-warn"><b>You are connected to the player over its wired port right now.</b> Applying this step changes that port’s address, so this page will drop. Reconnect over Wi-Fi first, or be ready to plug into the show switch and reach the player at its new address.</div>';
    }

    h += '<label class="sns-field">Show subnet</label>';
    h += '<select id="snsSubnet">';
    SEED.recommend.forEach(function (c, i) {
      h += '<option value="' + i + '"' + (i === st.subnetIdx ? " selected" : "") + '>' +
           esc(c.network + "/" + c.prefix) + "  (player " + c.address + ")  — " + esc(c.label) + '</option>';
    });
    h += '</select>';
    h += '<p class="sns-muted" id="snsSubnetWhy"></p>';

    // --- Addressing mode ---
    h += '<label class="sns-field" style="margin-top:16px;">How do controllers get their addresses?</label>';
    h += addrOpt("static", "Static — I assign IPs on each controller",
      "No DHCP server. You set a fixed address on every controller (recommended for Falcon and other gear that prefers static). Deterministic and DHCP-free.");
    h += addrOpt("dhcp", "Automatic (DHCP server)",
      "The player hands out addresses from a pool. Easiest if you don’t want to touch each controller, and it lets this wizard auto-discover them.");
    h += addrOpt("dhcpres", "Automatic with reservations",
      "DHCP, but each controller always gets the same address (pinned by its MAC). Deterministic and automatic — you provide each controller’s MAC.");

    h += '<div id="snsAddrDetail"></div>';

    h += '<div class="sns-note" id="snsPlan" style="margin-top:14px;"></div>';

    // --- mDNS reflector ---
    h += '<div style="margin-top:16px;padding-top:12px;border-top:1px solid rgba(127,127,127,.25);">';
    h += '<label style="font-weight:600;display:block;cursor:pointer;">' +
         '<input type="checkbox" id="snsMdns"' + (st.mdnsReflect ? " checked" : "") + '> ' +
         'Resolve <code>.local</code> names across both networks (mDNS reflector)</label>';
    h += '<p class="sns-muted" style="margin:4px 0 0;">Relays <code>.local</code> name lookups between your home Wi-Fi and the show subnet, so the player (and any device that advertises a name) can be found by name from either side. Recommended — it helps you get back in if addresses change. Toggling this restarts the mDNS service briefly.</p>';
    h += '</div>';

    // --- Advanced: internet access + DNS ---
    h += '<details style="margin-top:14px;"' + (st.internet ? " open" : "") + '><summary class="sns-muted">Advanced: let controllers reach the internet</summary>';
    h += '<div style="padding:8px 0 0;">';
    if (!canInternet) {
      h += '<p class="sns-muted">To let controllers reach the internet, the player has to re-save its Wi-Fi uplink (that’s where the NAT lives). Choose <b>Add a backup</b> or <b>Change my Wi-Fi</b> in the previous step — i.e. enter your Wi-Fi password — and this option unlocks. Left off, the show network stays isolated, which is what most setups want.</p>';
    } else {
      h += '<label style="font-weight:600;display:block;cursor:pointer;">' +
           '<input type="checkbox" id="snsNet"' + (st.internet ? " checked" : "") + '> ' +
           'Let controllers reach the internet through this player</label>';
      h += '<p class="sns-muted" style="margin:4px 0 8px;">Off by default — controllers usually only need the local show network. On, the player NATs them out your home Wi-Fi (for firmware pulls, time sync, etc.).</p>';
      h += '<div id="snsNetFields" style="' + (st.internet ? '' : 'display:none;') + '">';
      h += '<label style="font-weight:600;display:block;cursor:pointer;margin-top:6px;">' +
           '<input type="checkbox" id="snsDns"' + (st.dnsEnabled ? " checked" : "") + '> Also give controllers DNS (internet name resolution)</label>';
      h += '<div id="snsDnsFields" style="margin-top:6px;' + (st.dnsEnabled ? '' : 'display:none;') + '">' +
           '<label class="sns-field">DNS server</label>' +
           '<input type="text" id="snsDns1" value="' + esc(st.dns1) + '" placeholder="1.1.1.1" style="max-width:200px;">' +
           '<label class="sns-field">Secondary DNS (optional)</label>' +
           '<input type="text" id="snsDns2" value="' + esc(st.dns2) + '" placeholder="8.8.8.8" style="max-width:200px;">' +
           '<p class="sns-muted" style="margin-top:4px;">This also becomes the player’s own preferred DNS.</p>' +
           '</div>';
      h += '</div>';
    }
    h += '</div></details>';

    h += '</div>';
    var n = nav("← Back", function () { go("wifi"); }, "Next: Review →", function () { go("apply"); });
    el("snsBody").innerHTML = h + n.html;

    el("snsSubnet").onchange = function () { st.subnetIdx = parseInt(this.value, 10) || 0; renderAddrDetail(); updatePlan(); };
    ["static", "dhcp", "dhcpres"].forEach(function (k) {
      var o = el("snsAddr_" + k); if (o) o.onclick = function () { st.addrMode = k; renderShow(); };
    });
    el("snsMdns").onchange = function () { st.mdnsReflect = this.checked; };
    if (el("snsNet")) el("snsNet").onchange = function () {
      st.internet = this.checked; el("snsNetFields").style.display = this.checked ? "" : "none"; updatePlan();
    };
    if (el("snsDns")) el("snsDns").onchange = function () {
      st.dnsEnabled = this.checked; el("snsDnsFields").style.display = this.checked ? "" : "none";
    };
    if (el("snsDns1")) el("snsDns1").oninput = function () { st.dns1 = this.value.trim(); };
    if (el("snsDns2")) el("snsDns2").oninput = function () { st.dns2 = this.value.trim(); };
    n.wire();
    renderAddrDetail();
    updatePlan();

    function addrOpt(key, title, sub) {
      var sel = (st.addrMode === key) ? " sel" : "";
      return '<div class="sns-opt' + sel + '" id="snsAddr_' + key + '"><b>' + esc(title) + '</b><span class="sns-sub">' + sub + '</span></div>';
    }

    function renderAddrDetail() {
      var d = el("snsAddrDetail"); if (!d) return;
      var s = subnet(), base = s.network.replace(/\.0$/, "");
      if (st.addrMode === "static") {
        d.innerHTML = '<p class="sns-muted" style="margin-top:8px;">Give each controller a fixed address in <code>' + esc(s.network + "/" + s.prefix) +
          '</code> — e.g. <code>' + esc(base) + '.10</code>, <code>' + esc(base) + '.11</code>… Avoid <code>' + esc(s.address) +
          '</code> (the player). Set its gateway to <code>' + esc(s.address) + '</code>. You’ll register them by address in the next steps.</p>';
      } else {
        var h2 = '<div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:8px;">' +
          '<div><label class="sns-field" style="margin-top:0;">First address (.X)</label>' +
          '<input type="text" id="snsOffset" value="' + st.dhcpOffset + '" style="max-width:120px;"></div>' +
          '<div><label class="sns-field" style="margin-top:0;">Pool size</label>' +
          '<input type="text" id="snsPool" value="' + st.dhcpPool + '" style="max-width:120px;"></div></div>';
        if (st.addrMode === "dhcpres") {
          h2 += '<label class="sns-field">Reservations (MAC → address)</label><div id="snsResList"></div>' +
            '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">' +
            '<input type="text" id="snsResMac" placeholder="aa:bb:cc:dd:ee:ff" style="max-width:200px;">' +
            '<input type="text" id="snsResIp" placeholder="' + esc(base) + '.50" style="max-width:160px;">' +
            '<button class="buttons" id="snsResAdd" type="button">Add reservation</button></div>' +
            '<p class="sns-muted" style="margin-top:4px;">Optional — leave empty for a plain pool. Reserved addresses can sit outside the pool range.</p>';
        }
        d.innerHTML = h2;
        if (el("snsOffset")) el("snsOffset").oninput = function () { st.dhcpOffset = clampInt(this.value, 2, 250, 100); updatePlan(); };
        if (el("snsPool")) el("snsPool").oninput = function () { st.dhcpPool = clampInt(this.value, 1, 200, 50); updatePlan(); };
        if (el("snsResAdd")) el("snsResAdd").onclick = function () {
          var mac = (el("snsResMac").value || "").trim(), ip = (el("snsResIp").value || "").trim();
          if (!/^([0-9a-fA-F]{2}:){5}[0-9a-fA-F]{2}$/.test(mac)) { alert("Enter a MAC like aa:bb:cc:dd:ee:ff"); return; }
          if (!/^\d{1,3}(\.\d{1,3}){3}$/.test(ip)) { alert("Enter a valid IPv4 address"); return; }
          st.reservations.push({ mac: mac.toLowerCase(), ip: ip }); renderAddrDetail();
        };
        renderResList();
      }
    }

    function renderResList() {
      var box = el("snsResList"); if (!box) return;
      if (!st.reservations.length) { box.innerHTML = '<p class="sns-muted">None yet.</p>'; return; }
      var h3 = '<table class="sns-tbl"><tbody>';
      st.reservations.forEach(function (r, i) {
        h3 += '<tr><td><code>' + esc(r.mac) + '</code></td><td><code>' + esc(r.ip) + '</code></td>' +
              '<td><button class="buttons" data-res="' + i + '" type="button">Remove</button></td></tr>';
      });
      h3 += '</tbody></table>'; box.innerHTML = h3;
      Array.prototype.forEach.call(box.querySelectorAll("button[data-res]"), function (b) {
        b.onclick = function () { st.reservations.splice(parseInt(b.getAttribute("data-res"), 10), 1); renderAddrDetail(); };
      });
    }

    function updatePlan() {
      var s = subnet();
      el("snsSubnetWhy").innerHTML = "Chosen from the 172.16/12 private range because home routers almost never use it" +
        (SEED.wlan0.ssid ? " (and it avoids your home network)." : ".");
      var addrLine = (st.addrMode === "static")
        ? "<b>Controllers:</b> static IPs you assign in <code>" + esc(s.network + "/" + s.prefix) + "</code>"
        : "<b>Controllers get:</b> <code>" + esc(poolStart()) + "</code> – <code>" + esc(poolEnd()) + "</code> automatically" +
          (st.addrMode === "dhcpres" && st.reservations.length ? " (" + st.reservations.length + " reserved)" : "");
      el("snsPlan").innerHTML =
        "<b>Player (rescue door):</b> <code>" + esc(s.address) + "</code> &nbsp; <b>Netmask:</b> <code>" + esc(s.netmask) + "</code><br>" +
        addrLine + "<br>" +
        "<b>Internet for controllers:</b> " + (st.internet ? "on (NAT out Wi-Fi)" : "off (isolated)") +
        " &nbsp; <b>mDNS reflector:</b> " + (st.mdnsReflect ? "on" : "off");
    }
  }
  function clampInt(v, lo, hi, dflt) { v = parseInt(v, 10); if (isNaN(v)) return dflt; return Math.max(lo, Math.min(hi, v)); }

  // ===================================================================
  // STEP 3 (design step 4): Review & Apply
  // ===================================================================
  function renderApply() {
    stepHeader("apply");
    var s = subnet();
    var willWriteWifi = (st.wifiAction !== "keep");
    var h = '<div class="sns-card backdrop">';
    h += '<h3>Review &amp; apply</h3>';
    h += '<p class="sns-muted">Here’s exactly what will change. Nothing has been written yet.</p>';
    h += '<table class="sns-tbl"><tbody>';
    h += row("Home Wi-Fi (wlan0)", willWriteWifi
      ? (st.wifiAction === "backup"
          ? "Keep <b>" + esc(st.ssid) + "</b>, add backup <b>" + esc(st.backupSsid) + "</b>"
          : "Join <b>" + esc(st.ssid) + "</b>" + (st.backupSsid ? " + backup <b>" + esc(st.backupSsid) + "</b>" : ""))
      : "<span class=\"sns-muted\">unchanged</span>");
    h += row("Show subnet (eth0)", "static <b>" + esc(s.address) + "</b> / " + esc(s.netmask));
    if (st.addrMode === "static") {
      h += row("Controller addresses", "<b>static</b> — you assign them (no DHCP server)");
    } else if (st.addrMode === "dhcp") {
      h += row("Controller addresses", "DHCP server on — hands out <code>" + esc(poolStart()) + "</code>–<code>" + esc(poolEnd()) + "</code>");
    } else {
      h += row("Controller addresses", "DHCP server on (<code>" + esc(poolStart()) + "</code>–<code>" + esc(poolEnd()) + "</code>) with <b>" + st.reservations.length + "</b> reservation(s)");
    }
    h += row("Controller internet", st.internet
      ? "on — NAT out your home Wi-Fi"
      : "<span class=\"sns-muted\">off (isolated)</span>");
    h += row("DNS for controllers", (st.internet && st.dnsEnabled)
      ? ("on — hand out <code>" + esc(st.dns1) + "</code>" + (st.dns2 ? " , <code>" + esc(st.dns2) + "</code>" : ""))
      : "<span class=\"sns-muted\">off</span>");
    h += row("mDNS reflector", st.mdnsReflect
      ? "on — <code>.local</code> names resolve on both networks"
      : "<span class=\"sns-muted\">off</span>");
    h += '</tbody></table>';

    // Sequencing / lockout guidance
    var order = [];
    if (willWriteWifi) order.push("save Wi-Fi");
    order.push("save show subnet", "apply show subnet (eth0)");
    var applyWifi = willWriteWifi && (st.wifiAction === "change");
    if (willWriteWifi) order.push("apply Wi-Fi (wlan0)");

    if (applyWifi && SEED.serving === "wlan0") {
      h += '<div class="sns-warn"><b>Heads up:</b> you’re connected over Wi-Fi and you’re changing the Wi-Fi network. When Wi-Fi re-applies, this page will drop and you’ll need to reconnect your computer to <b>' + esc(st.ssid) + '</b>, then come back to <code>http://' + esc(SEED.host) + '.local</code>. FPP can’t auto-undo a Wi-Fi password, so double-check it’s right.</div>';
    } else {
      h += '<div class="sns-note">The show subnet is applied first, on <code>eth0</code> — the port you’re <b>not</b> using — so this page stays connected over <code>' + esc(SEED.serving || "wlan0") + '</code> throughout.</div>';
    }

    h += '<div id="snsLogWrap" style="display:none;margin-top:14px;"><div class="sns-log" id="snsLog"></div></div>';
    h += '<div id="snsConfirm"></div>';
    h += '</div>';
    var n = nav("← Back", function () { go("show"); }, "Apply now", runApply);
    el("snsBody").innerHTML = h + n.html;
    n.wire();

    function row(k, v) { return "<tr><th style=\"width:42%\">" + esc(k) + "</th><td>" + v + "</td></tr>"; }
  }

  var logLines = [];
  function logReset() { logLines = []; el("snsLogWrap").style.display = "block"; }
  function log(msg, cls) { logLines.push((cls === "bad" ? "✗ " : (cls === "ok" ? "✓ " : "• ")) + msg);
    el("snsLog").textContent = logLines.join("\n"); el("snsLog").scrollTop = el("snsLog").scrollHeight; }

  function runApply() {
    el("snsNext").disabled = true; el("snsBack").disabled = true;
    logReset();
    var s = subnet();
    var willWriteWifi = (st.wifiAction !== "keep");
    var applyWifi = willWriteWifi && (st.wifiAction === "change");

    var chain = Promise.resolve();

    // Internet for controllers = NAT on the uplink (wlan0), so it rides on the
    // wlan0 rewrite. It is gated in the UI to require credentials, so this is
    // only ever reached when we are writing wlan0 anyway.
    var wlanForward = (willWriteWifi && st.internet) ? 2 : 0;

    if (willWriteWifi) {
      chain = chain.then(function () {
        log("Saving Wi-Fi settings" + (wlanForward ? " (with internet sharing)" : "") + "…");
        var body = {
          INTERFACE: "wlan0", PROTO: "dhcp",
          SSID: st.ssid, PSK: st.psk, HIDDEN: st.hidden ? "1" : "", WPA3: st.wpa3 ? "1" : "",
          BACKUPSSID: st.backupSsid || "", BACKUPPSK: st.backupPsk || "",
          BACKUPHIDDEN: "", BACKUPWPA3: "",
          IPFORWARDING: wlanForward
        };
        return api("POST", "/network/interface/wlan0", body).then(chk("Wi-Fi settings saved"));
      });
    }

    if (willWriteWifi && st.internet && st.dnsEnabled && st.dns1) {
      chain = chain.then(function () {
        log("Setting DNS server for controllers…");
        return api("POST", "/network/dns", { DNS1: st.dns1, DNS2: st.dns2 || "" }).then(chk("DNS set to " + st.dns1));
      });
    }

    chain = chain.then(function () {
      var dhcpOn = (st.addrMode === "dhcp" || st.addrMode === "dhcpres");
      log(dhcpOn ? "Saving show subnet + DHCP server on eth0…" : "Saving show subnet on eth0 (static, no DHCP)…");
      // eth0 never NATs (routing is global once the uplink shares); it is the
      // private show side. PROTO is always static (the player owns .1).
      var body = {
        INTERFACE: "eth0", PROTO: "static",
        ADDRESS: s.address, NETMASK: s.netmask,
        DHCPSERVER: dhcpOn ? 1 : 0,
        IPFORWARDING: 0
      };
      if (dhcpOn) { body.DHCPOFFSET = st.dhcpOffset; body.DHCPPOOLSIZE = st.dhcpPool; }
      if (st.addrMode === "dhcpres" && st.reservations.length) {
        body.Leases = {}; st.reservations.forEach(function (r) { body.Leases[r.ip] = r.mac; });
      }
      return api("POST", "/network/interface/eth0", body).then(chk("Show subnet saved"));
    }).then(function () {
      log("Applying eth0 (bringing up the show network)…");
      return api("POST", "/network/interface/eth0/apply").then(chk("Show network is up on " + s.address));
    });

    if (st.mdnsReflect !== (SEED.mdns && SEED.mdns.reflector)) {
      chain = chain.then(function () {
        log((st.mdnsReflect ? "Enabling" : "Disabling") + " mDNS reflector…");
        return fetch(SEED.pageBase + "mdns.php&action=" + (st.mdnsReflect ? "enable" : "disable") + "&nopage=1")
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (j && j.ok) { log("mDNS reflector " + (st.mdnsReflect ? "on" : "off"), "ok"); }
            else { log("mDNS reflector change did not confirm (non-fatal)", "bad"); }
          }).catch(function () { log("mDNS reflector change failed (non-fatal)", "bad"); });
      });
    }

    chain = chain.then(function () {
      log("Verifying this page is still connected…");
      return selfCheck();
    });

    if (applyWifi) {
      chain = chain.then(function () {
        log("Applying Wi-Fi changes on wlan0… (this page may drop if you changed networks)");
        // Fire and don't hard-wait: the serving link may go away mid-request.
        api("POST", "/network/interface/wlan0/apply");
        return new Promise(function (res) { setTimeout(res, 2500); });
      });
    } else if (willWriteWifi) {
      // Backup-SSID / internet-sharing case: primary SSID unchanged, so
      // re-applying wlan0 keeps us connected but activates NAT + backup.
      chain = chain.then(function () {
        log("Re-applying Wi-Fi (same network) to activate the new settings…");
        return api("POST", "/network/interface/wlan0/apply").then(function () {}).catch(function () {});
      });
    }

    chain.then(function () {
      st.applied = true;
      log("Done.", "ok");
      el("snsConfirm").innerHTML = '<p class="sns-ok sns-big" style="margin-top:12px;">✓ Show Network configured.</p>';
      el("snsNext").disabled = false; el("snsBack").disabled = false;
      el("snsNext").textContent = "Next: Controllers →";
      el("snsNext").onclick = function () { go("controllers"); };
    }).catch(function (e) {
      log("Stopped: " + (e && e.message ? e.message : e), "bad");
      el("snsConfirm").innerHTML = '<div class="sns-warn">Something went wrong and the sequence stopped before finishing. ' +
        'Your home Wi-Fi connection was changed only if that step logged success above. ' +
        'You can go Back, adjust, and try again.</div>';
      el("snsBack").disabled = false;
      el("snsNext").disabled = false;
    });

    function chk(okMsg) {
      return function (r) {
        var good = r.ok && (!r.json || r.json.status === undefined || r.json.status === "OK");
        if (!good) { log((r.json && r.json.status) ? r.json.status : ("HTTP " + r.status), "bad"); throw new Error(okMsg + " failed"); }
        log(okMsg, "ok"); return r;
      };
    }
  }

  // Poll system/info to confirm the page can still reach the player.
  function selfCheck() {
    var tries = 0, max = 8;
    return new Promise(function (resolve, reject) {
      (function attempt() {
        tries++;
        api("GET", "/system/info").then(function (r) {
          if (r.ok) { log("Still connected (" + (SEED.serving || "wlan0") + " is fine)", "ok"); resolve(); }
          else if (tries < max) { setTimeout(attempt, 1500); }
          else { log("Could not confirm connectivity — if this page is blank, reconnect per your Show Network card.", "bad"); resolve(); }
        });
      })();
    });
  }

  // ===================================================================
  // STEP 4 (design step 5a): Controllers / proxies
  // ===================================================================
  function renderControllers() {
    stepHeader("controllers");
    var s = subnet();
    var staticMode = (st.addrMode === "static");
    var h = '<div class="sns-card backdrop">';
    h += '<h3>Show controllers</h3>';
    if (staticMode) {
      h += '<p class="sns-muted">You’re assigning static IPs. On each controller, set a fixed address in <code>' + esc(s.network + "/" + s.prefix) + '</code> (gateway <code>' + esc(s.address) + '</code>), plug it into the show switch, then add it here by that address. FPP will reverse-proxy its web UI so you can reach it from your home network.</p>';
    } else {
      h += '<p class="sns-muted">Plug your controllers into the show switch and power them on — they’ll get an address from this player automatically. Register each one and FPP will reverse-proxy its web UI so you can reach it from your home network.</p>';
    }
    if (!staticMode) {
      h += '<div style="display:flex;gap:8px;align-items:center;margin:10px 0;">' +
           '<button class="buttons" id="snsRefresh" type="button">Refresh discovered devices</button>' +
           '<span class="sns-muted" id="snsDiscMsg"></span></div>';
      h += '<div id="snsDisc"></div>';
      h += '<hr style="opacity:.3;margin:16px 0;">';
    }
    h += '<label class="sns-field">Add a controller by address</label>';
    h += '<div style="display:flex;gap:8px;flex-wrap:wrap;">' +
         '<input type="text" id="snsAddIp" placeholder="' + esc(poolStart()) + '" style="max-width:200px;">' +
         '<input type="text" id="snsAddDesc" placeholder="name (e.g. Mega Tree)" style="max-width:220px;">' +
         '<button class="buttons" id="snsAdd" type="button">Add</button></div>';
    h += '<h4 style="margin-top:18px;">Registered controllers</h4><div id="snsProxies"></div>';
    h += '</div>';
    var n = nav("← Back", function () { go("apply"); }, "Finish →", function () { go("done"); });
    el("snsBody").innerHTML = h + n.html;
    n.wire();

    if (el("snsRefresh")) el("snsRefresh").onclick = discover;
    el("snsAdd").onclick = function () {
      var ip = el("snsAddIp").value.trim(), d = el("snsAddDesc").value.trim();
      if (!/^\d{1,3}(\.\d{1,3}){3}$/.test(ip)) { alert("Enter a valid IPv4 address (e.g. " + poolStart() + ")."); return; }
      el("snsAdd").disabled = true;
      var q = d ? ("?Description=" + encodeURIComponent(d)) : "";
      api("POST", "/proxies/" + ip + q).then(function () { el("snsAddIp").value = ""; el("snsAddDesc").value = ""; el("snsAdd").disabled = false; loadProxies(); });
    };
    loadProxies();
    if (!staticMode) discover();
  }

  function discover() {
    var box = el("snsDisc"); if (!box) return;
    box.innerHTML = '<p class="sns-muted">Looking for devices on the show network…</p>';
    // Prefer the pure-REST source: GET eth0 returns CurrentLeases {ip: mac}.
    // Fall back to the leases.php helper on builds that don't surface it.
    api("GET", "/network/interface/eth0").then(function (r) {
      var cl = r.json && r.json.CurrentLeases;
      if (cl && typeof cl === "object" && Object.keys(cl).length) {
        return Object.keys(cl);
      }
      return fetch(SEED.pageBase + "leases.php&iface=eth0&nopage=1")
        .then(function (x) { return x.json(); })
        .then(function (j) { return (j && j.leases) || []; });
    }).then(function (leases) {
      if (!leases.length) {
        box.innerHTML = '<p class="sns-muted">No devices seen yet. Make sure controllers are plugged into the show switch and powered on, then Refresh. You can also add one by address below.</p>';
        return;
      }
      var h = '<table class="sns-tbl"><thead><tr><th>Discovered address</th><th></th></tr></thead><tbody>';
      leases.forEach(function (ip) {
        h += '<tr><td><code>' + esc(ip) + '</code></td><td><button class="buttons" data-ip="' + esc(ip) + '">Register</button></td></tr>';
      });
      h += '</tbody></table>';
      box.innerHTML = h;
      Array.prototype.forEach.call(box.querySelectorAll("button[data-ip]"), function (b) {
        b.onclick = function () { b.disabled = true; api("POST", "/proxies/" + b.getAttribute("data-ip")).then(function () { loadProxies(); discover(); }); };
      });
    }).catch(function () { box.innerHTML = '<p class="sns-muted">Discovery unavailable — add controllers by address below.</p>'; });
  }

  function loadProxies() {
    var box = el("snsProxies");
    api("GET", "/proxies").then(function (r) {
      var list = Array.isArray(r.json) ? r.json : [];
      if (!list.length) { box.innerHTML = '<p class="sns-muted">None yet.</p>'; return; }
      var h = '<p class="sns-muted" style="margin:4px 0 2px;">Status: ' +
              '<span class="sns-dot sns-g"></span> online &nbsp; ' +
              '<span class="sns-dot sns-a"></span> responds to ping, web UI not answering &nbsp; ' +
              '<span class="sns-dot sns-r"></span> offline &nbsp; ' +
              '<button class="buttons" id="snsStatus" type="button" style="margin-left:6px;">Check now</button></p>';
      h += '<table class="sns-tbl"><thead><tr><th>Status</th><th>Controller</th><th>Name</th><th>Open</th><th></th></tr></thead><tbody>';
      var hosts = [];
      list.forEach(function (p) {
        var host = p.host || p.ProxyIp || "";
        hosts.push(host);
        var sid = "snsSt_" + host.replace(/[^0-9]/g, "_");
        h += '<tr><td><span class="sns-dot sns-u" id="' + sid + '" title="checking…"></span></td>' +
             '<td><code>' + esc(host) + '</code></td><td>' + esc(p.description || "") + '</td>' +
             '<td><a class="buttons" href="/' + esc(host) + '/" target="_blank" rel="noopener">UI ↗</a></td>' +
             '<td><button class="buttons" data-del="' + esc(host) + '">Remove</button></td></tr>';
      });
      h += '</tbody></table>';
      box.innerHTML = h;
      Array.prototype.forEach.call(box.querySelectorAll("button[data-del]"), function (b) {
        b.onclick = function () { b.disabled = true; api("DELETE", "/proxies/" + b.getAttribute("data-del")).then(loadProxies); };
      });
      if (el("snsStatus")) el("snsStatus").onclick = function () { pollStatus(hosts); };
      scheduleStatus(hosts);
      pollStatus(hosts);
    });
  }

  var statusTimer = null;
  function clearStatus() { if (statusTimer) { clearInterval(statusTimer); statusTimer = null; } }
  function scheduleStatus(hosts) { clearStatus(); statusTimer = setInterval(function () { pollStatus(hosts); }, 20000); }

  function setDot(host, cls, title) {
    var e = el("snsSt_" + host.replace(/[^0-9]/g, "_"));
    if (e) { e.className = "sns-dot " + cls; e.title = title; }
  }

  // Red/amber/green: ping first (reachable at all?), then probe the proxied
  // web UI (same-origin via the player's Apache proxy) to tell "online" from
  // "powered but web server down".
  function pollStatus(hosts) {
    hosts.forEach(function (host) {
      setDot(host, "sns-u", "checking…");
      fetch(SEED.pageBase + "ping.php&ip=" + encodeURIComponent(host) + "&nopage=1")
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.alive) { setDot(host, "sns-r", "offline (no ping response)"); return; }
          var msTxt = (j.ms != null) ? (" — " + j.ms + " ms") : "";
          var ctrl = ("AbortController" in window) ? new AbortController() : null;
          var to = setTimeout(function () { if (ctrl) ctrl.abort(); }, 3000);
          fetch("/" + host + "/", { method: "GET", signal: ctrl ? ctrl.signal : undefined, redirect: "manual" })
            .then(function () { clearTimeout(to); setDot(host, "sns-g", "online" + msTxt); })
            .catch(function () { clearTimeout(to); setDot(host, "sns-a", "responds to ping but web UI not answering" + msTxt); });
        })
        .catch(function () { setDot(host, "sns-r", "status check unavailable"); });
    });
  }

  // ===================================================================
  // STEP 5 (design step 5b): Done + printable Show Network card
  // ===================================================================
  function renderDone() {
    stepHeader("done");
    var s = subnet();
    var h = '<div class="sns-card backdrop">';
    h += '<h3 class="sns-ok">Your Show Network is set up</h3>';
    h += '<p>Keep this card somewhere you’ll find it next season. It’s how you get back in if your home network changes.</p>';

    h += '<div id="snsCard">';
    h += '<h4>🎄 Show Network card — ' + esc(SEED.host) + '</h4><dl>';
    h += '<dt>Reach the player (home Wi-Fi)</dt><dd>http://' + esc(SEED.host) + '.local</dd>';
    h += '<dt>Main Wi-Fi</dt><dd>' + esc(st.wifiAction === "change" ? st.ssid : (SEED.wlan0.ssid || "(set in FPP)")) + '</dd>';
    if (st.backupSsid || SEED.wlan0.backupSsid) h += '<dt>Backup Wi-Fi</dt><dd>' + esc(st.backupSsid || SEED.wlan0.backupSsid) + '</dd>';
    if (st.mdnsReflect) h += '<dt>Reach by name</dt><dd>' + esc(SEED.host) + '.local works on home Wi-Fi and the show network</dd>';
    h += '<dt>Wired rescue door</dt><dd>plug a laptop into the show switch → http://' + esc(s.address) + '</dd>';
    h += '<dt>Show subnet</dt><dd>' + esc(s.network + "/" + s.prefix) +
         (st.addrMode === "static"
            ? ' (controllers = static IPs you assigned)'
            : ' (controllers ' + esc(poolStart()) + '–' + esc(poolEnd()) + ')') + '</dd>';
    h += '</dl></div>';

    h += '<p style="margin-top:14px;"><button class="buttons btn-primary" id="snsPrint" type="button">Print this card</button> ' +
         '<a class="buttons" href="' + SEED.pageBase + 'index.php">Back to start</a></p>';

    h += '<div class="sns-note" style="margin-top:14px;"><b>If you ever can’t reach the player:</b> ' +
         '(1) try <code>http://' + esc(SEED.host) + '.local</code>; ' +
         '(2) switch your phone hotspot on if you set a backup SSID; ' +
         '(3) plug a laptop into the show switch and browse to <code>http://' + esc(s.address) + '</code>.</div>';
    h += '</div>';
    el("snsBody").innerHTML = h;
    el("snsPrint").onclick = function () { window.print(); };
  }

  // ---- router ----
  function go(step) {
    clearStatus(); // stop any controller status polling when leaving a step
    // Guard: don't let people reach Controllers/Done before applying.
    if ((step === "controllers" || step === "done") && !st.applied) { step = "apply"; }
    st.step = step;
    window.scrollTo(0, 0);
    ({ wifi: renderWifi, show: renderShow, apply: renderApply, controllers: renderControllers, done: renderDone }[step])();
  }

  go("wifi");
})();
</script>
