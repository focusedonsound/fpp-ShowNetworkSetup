<?php
/**
 * Show Network Setup - Step 1: Detect & Classify (read-only).
 *
 * This page makes NO changes. It inspects the device through FPP's own local
 * REST API (see inc/detect.php), feature-detects the endpoints the full
 * wizard needs, works out which interface you are connected through, and
 * classifies the current state (greenfield vs. an existing Show Network).
 * When the device is ready it hands off to wizard.php for the mutating steps.
 */

require_once __DIR__ . "/inc/detect.php";
$S = sns_detect();

$f = $S["features"];
$byName = $S["interfaces"];
$servingIface = $S["servingIface"];
$showConfigured = $S["showConfigured"];
$mode = $S["mode"];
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
        <p>FPP version detected: <b><?= htmlspecialchars($S["fppVer"]) ?></b></p>
        <table class="table table-sm" style="max-width:640px;">
          <thead><tr><th>Capability</th><th>Status</th></tr></thead>
          <tbody>
            <?php
            $rows = [
                "FPP 10.x or newer"             => $S["fppMajor"] >= 10,
                "Network interface API"         => $f["network/interface"],
                "Proxy API"                     => $f["proxies"],
                "WiFi status / diagnostics API" => $f["network/wifi/status"],
                "Gateway API"                   => $f["network/gateway"],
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
        <?php if (!$S["ready"]): ?>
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
              else if ($name === "eth0") $role = $showConfigured ? "Show Network (private, static)" : "Not yet a Show Network";
              else if (strpos($name, "wl") === 0) $role = "Wireless";
              else if (strpos($name, "eth") === 0 || strpos($name, "en") === 0) $role = "Wired";
            ?>
              <tr>
                <td><code><?= htmlspecialchars($name) ?></code></td>
                <td><code><?= htmlspecialchars(sns_first_ipv4($if)) ?></code></td>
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
          <p class="text-muted">Could not match your address (<code><?= htmlspecialchars($S["client"]) ?></code>)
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
             (static <code><?= htmlspecialchars($S["eth0cfg"]["CurrentAddress"] ?? ($S["eth0InlineCfg"]["ADDRESS"] ?? "?")) ?></code>, DHCP server on).
             The wizard will open in <b>edit mode</b> so you can change one thing without rebuilding it.</p>
          <p>Registered controllers (proxies): <b><?= count($S["proxies"]) ?></b></p>
        <?php else: ?>
          <p><b>No Show Network is configured yet.</b> The wizard will open in
             <b>first-run mode</b> and walk you through standing one up:</p>
        <?php endif; ?>
        <ol>
          <li>Join your home WiFi on <code>wlan0</code> (with an optional phone-hotspot backup).</li>
          <li>Create the private show subnet on <code>eth0</code> (static addressing or a DHCP server &mdash; your choice).</li>
          <li>Apply the changes safely (confirm-or-revert on the WiFi step).</li>
          <li>Discover and register your show controllers.</li>
          <li>Validate everything, then print your <b>Show Network card</b> (rescue address, backup SSID, etc.).</li>
        </ol>
        <?php if ($S["ready"]): ?>
          <a class="buttons btn-primary" href="plugin.php?plugin=fpp-ShowNetworkSetup&page=www/wizard.php">
            Start the wizard &rarr;
          </a>
        <?php else: ?>
          <button class="buttons btn-primary" disabled title="This FPP build is missing required capabilities">
            Start the wizard &rarr;
          </button>
          <span class="text-muted" style="margin-left:10px;">(Update FPP to 10.x to enable this.)</span>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>
