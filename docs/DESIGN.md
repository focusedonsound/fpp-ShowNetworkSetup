# fpp-ShowNetworkSetup — Design Spec

**Status:** Draft for review · **Date:** 2026-12-02
**Author:** Nick Scilingo
**Grounded against:** FPP checkout `feat/plugin-update-navbar-icon` (`www/api/controllers/network.php`, `www/api/controllers/proxies.php`, `src/boot/FPPINIT_Network.cpp`)

---

## 1. Problem

New FPP users typically land in one of two network topologies:

### Config #1 — Flat network
The FPP player and every show controller (Falcon, BeagleBone, ESPixelStick, etc.)
are all clients on the home LAN (e.g. `192.168.1.x`). Everything is mutually
reachable; the home router does all addressing. Simple, but show traffic (E1.31
multicast / DDP) shares the home WiFi with everything else.

### Config #2 — Proxied / dual-NIC ("Show Network")
- `wlan0` joins the **home WiFi** so the operator can reach the player's UI from a
  laptop or phone.
- `eth0` owns a **private wired segment** (e.g. `192.168.50.1/24`): the player is the
  gateway + DHCP server, and all show controllers sit on static (or statically
  leased) IPs on that segment behind a switch.
- FPP's reverse proxy bridges the two, so a controller's own UI is reachable
  *through* the player, and the player sends show data out `eth0`.

"Show Network" is the community's name for that private `eth0` segment.

**Config #2 is powerful but error-prone to stand up by hand** — it spans the Network
page, the Proxies page, a DHCP server, IP forwarding, and Channel Outputs, and one
wrong step during the interface switch can strand the device with no path back in.
This plugin makes standing it up a guided, recoverable operation.

### 1a. The recurring field failure: stale network config → lost device
The single most common support case (seen repeatedly in the help Zoom room): a user
configured FPP a year ago, then their **home network changed** (new ISP, new router,
new SSID/password, new IP range). Now the device won't join WiFi, and — in a Show
Network config — plugging a laptop into the *home* router doesn't reach it either,
because `eth0` is a private island.

Root cause is usually misdiagnosed. With a DHCP `wlan0`, an IP-range change alone is
harmless (the device just re-leases). The device is actually lost because:
- the **SSID/password changed**, so `wlan0` can no longer associate; or
- `wlan0` was set **static** to last year's subnet, so it associates onto an
  unreachable address.

FPP ships a fallback (bring up its own hotspot after a period with no connection),
but it relies on the radio supporting AP mode, which **many USB adapters and some
onboard radios do not**, so it can't be the only safety net.

**This plugin treats recoverability as a first-class goal, not an afterthought
(see §7).** A correctly configured Show Network should be *easier* to recover than a
flat one, because the wired show switch is a rescue door that always works.

---

## 2. Goals / Non-goals

### Goals
- Guide a non-expert through standing up a Show Network (Config #2) end to end.
- Drive **only existing FPP core REST endpoints** — no new privileged plumbing — so
  the logic is portable into core later with minimal surface change.
- Be **safe against self-lockout** at every step (see §6).
- Bake in **resilient access** so a later home-network change doesn't strand the
  device (see §7).
- Be **idempotent / re-runnable**: detect an existing Show Network and let the user
  change one thing without rebuilding (see §4).

### Non-goals
- Not an ongoing network-management tool. After setup, FPP's own Network page owns
  day-to-day management. This is the one-time stand-up (re-runnable to make changes).
- Does not replace or reimplement core's network/proxy code.
- Does not manage the show controllers' own firmware/config beyond putting them on
  the Show Network and registering them as proxies.
- No new OS-level privileged helpers; if a needed capability isn't exposed by a core
  endpoint, that becomes a proposed core change, not plugin-side privilege.

---

## 3. What core already gives us (endpoint map)

Config #2 decomposes entirely into endpoints that already exist. The plugin
orchestrates; core applies.

| Step | Endpoint | Notes |
|---|---|---|
| Enumerate interfaces + live IPs + wifi signal | `GET /api/network/interface` | Discover current state |
| Read one interface's saved + live config | `GET /api/network/interface/{iface}` | Includes `CurrentAddress`, DHCP leases |
| Scan for home WiFi | `GET /api/network/wifi/scan/{iface}` | Powers SSID picker; handles AP-mode-busy with cached results |
| Diagnose connection ("why not connected") | `GET /api/network/wifi/status/{iface}` | Returns human-readable `reason`, `hotspotActive`, `ssidVisible` |
| Save `wlan0` (home) config | `POST /api/network/interface/wlan0` | `PROTO=dhcp`, `SSID`/`PSK`/`WPA3`/`HIDDEN`, `BACKUPSSID`/`BACKUPPSK`, `ROUTEMETRIC` |
| Save `eth0` (show) config | `POST /api/network/interface/eth0` | `PROTO=static`, `ADDRESS`, `NETMASK`, `DHCPSERVER=1`, `DHCPOFFSET`, `DHCPPOOLSIZE`, `IPFORWARDING=1` |
| Apply one interface live | `POST /api/network/interface/{iface}/apply` | Runs `fppinit setupNetwork <iface>` |
| Default gateway (global) | `GET`/`POST /api/network/gateway` | Gateway is global, not per-interface, in current core |
| DNS | `GET`/`POST /api/network/dns` | Optional |
| Proxy list (controllers reachable via player UI) | `GET`/`POST /api/proxies`, `POST`/`DELETE /api/proxies/{ip}` | Writes `proxy-config.conf`, graceful Apache reload |
| Known remote FPPs (discovery) | `GET /api/remotes` | Seed candidate controllers from multiSync |

Key properties we rely on:
- **Save and apply are separate calls.** The plugin can stage both interface configs,
  then apply in a controlled order (atomicity + ordering control).
- `DHCPSERVER` / `IPFORWARDING` / `DHCPOFFSET` / `DHCPPOOLSIZE` are all written through
  the single interface `POST`, so the whole show-side stack is one config write.
- `setupNetwork` already handles generating systemd `.network` files, the DHCP server,
  IP forwarding (`net.ipv4.ip_forward`), and hostapd.

---

## 4. Run modes (idempotency)

On launch the plugin inspects current state (`GET /api/network/interface` for each
iface + `GET /api/proxies`) and branches:

- **Greenfield** — no Show Network detected (`eth0` not static / no DHCP server) →
  full guided stand-up.
- **Edit / re-run** — existing Show Network found → show the current picture
  (show subnet, DHCP range, forwarding state, proxied controllers, backup SSID) and
  let the user change one thing without disturbing the rest.

The edit path is also the primary way to **recover a half-finished setup**, so it is
built from the start rather than bolted on.

---

## 5. Step flow

Ordering is chosen so the interface that is *carrying the operator's session* is
touched last (or with explicit reconnect guidance) — see §6.

1. **Welcome + detect.** Identify interfaces, which one is serving this session, and
   whether a Show Network already exists (→ pick run mode).
2. **Home WiFi (`wlan0`).** SSID picker (from scan) + password; force `PROTO=dhcp`;
   set a `ROUTEMETRIC` so `wlan0` is the default route to the internet. Offer/strongly
   encourage a **backup SSID** (e.g. the operator's phone hotspot). *(Revert-timer
   protected — §6.)*
3. **Show subnet (`eth0`).** Choose/confirm the private subnet — **smart default:
   read `wlan0`'s current home subnet and auto-pick a non-overlapping show subnet in
   `172.16.0.0/12`, default `172.16.1.0/24`, player at `.1`** (see §9.2 for why), editable
   — `PROTO=static`, `DHCPSERVER=1`,
   `DHCPOFFSET`/`DHCPPOOLSIZE`, `IPFORWARDING=1`. Explain this in plain terms.
4. **Apply.** Apply `eth0` and `wlan0` in the safe order for the detected session path.
5. **Controllers.** Discover devices on the show subnet (DHCP leases + `/api/remotes`),
   let the user name them and register each as a proxy (`POST /api/proxies`). Optionally
   convert DHCP leases to static reservations.
6. **Validate.** Confirm `wlan0` is associated + has a lease (`wifi/status`), the show
   subnet is up, forwarding is on, and each proxied controller answers.
7. **Summary / Show Network card.** Emit the saveable one-screen summary (§7.6).

---

## 6. Safety model (anti-lockout)

**The lockout moment is `apply` on the interface carrying the operator's browser
session.** Important asymmetry found in core: `network_delete_interface` *refuses* to
cut the connection serving the request (it runs `ip route get $REMOTE_ADDR` and checks
the device), but **`network_apply_interface` has no such guard** — it just runs
`setupNetwork`. So the plugin must own this safety itself.

Mitigations:

1. **Serving-interface detection.** Reuse core's own technique — resolve the client's
   route (`ip route get <client-ip>`) to learn whether the operator is on `wlan0` or
   `eth0`, and sequence the dangerous step accordingly (do it last; warn; give the new
   address to reconnect to).
2. **Revert timer on the `wlan0` join (recommended, wlan0-only).** Apply the new home
   WiFi, then require the user to click **Confirm** within ~90 s. If they don't (because
   the new config knocked them off the home LAN), auto-revert to the previous `wlan0`
   config. This is the one step that can strand the device off the home LAN entirely;
   the `eth0` step is lower-risk and covered by the wired rescue + re-run recovery.
   *(Open question — see §9.)*
3. **Hotspot fallback as the backstop.** `EnableTethering` mode 0 ("if no connection")
   brings up FPP's own hotspot (`192.168.8.1`) when no configured network comes up. The
   wizard **verifies this is armed before touching anything** and warns if the radio
   can't do AP mode (§7.5).
4. **Stage-then-apply.** Never apply a half-written config: write both interface configs
   first, validate, then apply.

---

## 7. Resilient Access & Recovery (first-class)

Directly targets §1a. The principle: **multiple independent access nets, so no single
home-network change strands the device.**

### 7.1 Access by name (convenience), fixed IP (guarantee)
Promote `http://fpp.local` (mDNS) as the easy address — it survives a router IP-range
change for the common DHCP-`wlan0` case. **Verified:** FPP publishes its hostname +
`_fppd._udp` service with `AVAHI_IF_UNSPEC` (all interfaces) and ships no
`avahi-daemon.conf` interface restriction, so `fpp.local` *is* answered on the `eth0`
show segment, not just `wlan0` (`src/MDNSManager.cpp`). **But** client-side mDNS support is
unreliable (Windows without Bonjour, older Android) — that is the real cause of "mDNS works
sometimes." So `fpp.local` is offered as the convenience while the **fixed rescue IP
(`172.16.1.1`) remains the guaranteed path** (§7.4). The rescue card leads with the IP.

### 7.2 `wlan0` is always DHCP
The plugin refuses to set the home-facing interface static. A router swap that keeps
the SSID then just re-leases automatically — no lost device.

### 7.3 Backup SSID = the operator's phone
Encourage setting `BACKUPSSID`/`BACKUPPSK` to the operator's phone hotspot. When the
home router changes, the device can fall back to a network the operator carries with
them — and this works even on radios that can't host an AP.

### 7.4 The show switch is a documented wired rescue door
Because `eth0` runs a DHCP server for the controllers, **a laptop plugged into the show
switch auto-gets an address and reaches the player at its fixed `172.16.1.1`** — no
manual static IP on the laptop. This is the rescue path that works even when the Pi's
hotspot doesn't. The wizard teaches it explicitly and puts it on the summary card.

### 7.5 Honest hotspot pre-flight
Test whether this device's `wlan0` actually supports AP mode and report plainly:
"hotspot safety net ✅ armed / ❌ not available on this adapter." If unavailable, lean
the messaging on §7.3 (phone backup) and §7.4 (wired rescue).

### 7.6 The "Show Network card"
At completion, emit a one-screen, saveable/printable summary to tape inside the
controller box:
- Access by name: `http://fpp.local`
- **Wired rescue:** plug laptop into show switch → `http://172.16.1.1`
- Show subnet + DHCP range
- Home WiFi SSID + backup SSID
- Hotspot net: armed / not available
- Date configured

---

## 8. Plugin structure & core-migration path

- Standard FPP plugin (`pluginInfo.json`, menu entry under **Setup**, PHP/JS UI served
  from the plugin, calling the core REST API).
- **The valuable IP is the "brain"**: detect → plan → pre-flight → stage → apply in safe
  order → confirm-or-revert → validate → summarize. Keep the *application* layer thin and
  swappable (every OS change goes through a core endpoint).
- **Migration to core:** because the plugin already calls only core endpoints, folding it
  into core's Setup menu is mostly a UI relocation — the brain is unchanged. Strong pitch:
  "all the logic, zero new privileged plumbing."
- **Credential handling:** `GET /api/network/interface` returns the WiFi **PSK in
  cleartext** in its `config` block (confirmed live on 9.5.3). The plugin must mask it in
  the UI, never write it to logs or state, and never send it off-device. (Not ours to fix
  in core, but ours to handle safely.)
- **Feature-detection required:** several endpoints the full flow wants (`wifi/status`,
  `gateway`, …) 404 on FPP 9.5.3. The plugin probes endpoint availability at launch and
  adapts, rather than assuming a version.
- Candidate small core improvements surfaced by this work (propose separately, not
  required for the POC):
  - A serving-interface guard on `network_apply_interface` (parity with delete).
  - An optional apply-with-confirm/revert primitive in core.

---

## 9. Open questions / decisions

1. **Revert timer** — confirmed approach: include it, **`wlan0`-only**, ~90 s confirm.
   (Recommended default; flagged for final sign-off.)
2. **Default show subnet** — DECIDED: `172.16.0.0/12` block (consumer/mesh gear almost
   never uses it; isolated non-roaming segment so hotel/cafe-collision caveat N/A).
   Default `172.16.1.0/24`, player `172.16.1.1`, **with smart collision-avoidance**: the
   wizard reads `wlan0`'s home subnet and auto-bumps the show octet if they overlap.
   Explicitly avoid `192.168.0/1.x` (ubiquitous), `192.168.50.x` (Asus ROG),
   `192.168.4–7.x` (eero /22 + BBB USB gadget `192.168.6/7`), `192.168.8.x` (FPP hotspot),
   `192.168.68.x` (TP-Link Deco/Mercusys), `192.168.86.x` (Google Nest), `10.0.0.x`
   (Comcast/Xfinity). Refs: OpenVPN "numbering private subnets"; CapyToolkit/myipcat/TP-Link
   router-default lists.
3. **Dual-NIC routing** — RESOLVED on a live box (`192.168.0.49`, FPP 9.5.3, both NICs
   DHCP on `192.168.0.0/24`): both interfaces installed a default route at equal metric
   1024, and `ip route get 8.8.8.8` resolved via `eth0` — i.e. **with two gateways at a
   tie the default route is non-deterministic**, which is exactly why a show network must
   not leave `eth0` able to install one. In the real config this is a non-issue: `eth0` is
   **static with no `GATEWAY`**, so it installs only the on-link show-subnet route and
   never a default route → `wlan0`'s DHCP default route wins cleanly. `ROUTEMETRIC` on
   `wlan0` is therefore belt-and-suspenders, not load-bearing, *provided* `eth0` is
   static-without-gateway (which the wizard guarantees). **Design rule: the wizard does NOT
   set a global gateway for a show network** — it relies on `wlan0`'s DHCP-supplied gateway.
4. **mDNS on `eth0`** — RESOLVED (server side): FPP publishes with `AVAHI_IF_UNSPEC` and
   ships no avahi interface restriction, so `fpp.local` is answered on the show segment
   (`src/MDNSManager.cpp`). Remaining caveat is purely client-side mDNS support → keep the
   fixed rescue IP as the guaranteed path, `fpp.local` as convenience.
5. **Controller static reservations** — offer to convert discovered DHCP leases to static
   reservations in step 5, or leave on DHCP?
6. **Minimum FPP version** — PARTIALLY RESOLVED by live probing FPP **9.5.3** (`v9.5`):
   - `GET /api/network/interface[/{iface}]` ✅ (includes `config` block w/ SSID/PSK)
   - `GET /api/proxies` ✅ (and the proxy CRUD)
   - `GET /api/network/wifi/status/{iface}` ❌ **404** (not in 9.5.3)
   - `GET /api/network/gateway` ❌ **404** (not in 9.5.3)

   So the richer diagnostics/gateway endpoints read from the dev checkout are **newer than
   9.5.3** (present on the `feat/*` branch ≈ FPP 10.x). **Decision direction: baseline FPP
   10.x** for the full experience, and **feature-detect** each endpoint so the plugin
   degrades gracefully (or refuses with a clear "update FPP" message) on older cores rather
   than erroring. Confirm the exact 10.x that first shipped `wifi/status`, `wifi/scan`,
   `gateway`, `dns`, interface `delete`, and `BACKUPSSID` handling.
   **DEFERRED (2026-12-02):** exact-version probe postponed — the only live 10.x dual-NIC
   boxes (Clark v10.4, Audrey v10.2) are in production and not to be touched now. A tester
   will confirm when we reach implementation. Until then the plugin assumes **FPP 10.x
   baseline + runtime feature-detection**, which is safe regardless of the exact number.
7. **AP-mode capability test** — exact probe to classify a radio as hotspot-capable.

---

## 10. Summary

`fpp-ShowNetworkSetup` is a one-time (re-runnable) guided wizard that stands up a Show
Network using only core's existing REST API, is safe against self-lockout, and — most
distinctively — makes the resulting configuration **recoverable by design** so the
"home network changed and now I can't reach my device" failure stops happening.

---

## 11. Implementation notes (resolved during the build)

Grounded on live test box **`192.168.0.106`** (`FPP-Ellen`, PocketBeagle, FPP **10.5**),
a genuine dual-NIC greenfield (wlan0 = real Wi-Fi dongle on home LAN; eth0 = USB wired).

1. **Version question closed.** FPP 10.5 returns 200 for `network/wifi/status`,
   `network/gateway`, `network/wifi/scan`, and `proxies`. The compatibility gate passes on
   10.5; the plugin still feature-detects at runtime and refuses older cores with a clear
   message. (10.x inlines a full `config` block per interface in the list response; a
   single-interface GET with no saved config returns `{status,CurrentAddress,CurrentNetmask}`
   with no `PROTO`, which reads correctly as greenfield.)

2. **PSK-wipe is the real lockout hazard, not just apply.** `network_set_interface()`
   rewrites `config/interface.<name>` from scratch on every POST, and the API never returns
   the saved PSK (only `PSKSet`). So the wizard **never POSTs wlan0 unless the operator has
   (re)entered credentials** — a "keep my Wi-Fi" choice writes nothing. Adding a backup SSID
   therefore requires re-entering the primary password (explained in-UI), because the whole
   wlan0 config is rewritten.

3. **Serving-interface detection uses `SERVER_ADDR`,** matched to the interface's own IP —
   the address the request landed on — not a client-subnet guess. In the pre-Show-Network
   state both NICs sit on one home subnet, so a client-subnet match is ambiguous; there the
   wizard stays neutral and uses its "confirm before the risky step" path.

4. **Apply ordering.** eth0 (the show side) is saved and applied first, so a wlan0-connected
   session is never cut. A live log + a `system/info` self-check confirm connectivity before
   the wizard advances. eth0 static is written with **no GATEWAY** (per §1-routing finding),
   plus `DHCPSERVER=1`, `DHCPOFFSET`/`DHCPPOOLSIZE`, `IPFORWARDING=1`.

5. **True auto-revert of a wlan0 credential change is not possible via pure REST** (the API
   won't read back the old PSK to restore it). The wizard therefore steers away from changing
   the *serving* wlan0 (default "keep"), and when the operator insists it warns plainly and
   treats reconnection as manual, backed by the printed rescue card. A future server-side
   config snapshot could add real auto-revert, at the cost of the pure-REST property.

6. **AJAX from a plugin page needs `nopage=1`.** `plugin.php` wraps `page=` output in FPP's
   HTML chrome unless `nopage=1` is set; the JSON helper (`leases.php`, used for controller
   discovery) is fetched with `&nopage=1` and its own `&iface=` param.

7. **Controller discovery** prefers the pure-REST source — `GET /api/network/interface/eth0`
   returns `CurrentLeases` (`{ip: mac}`) directly — and falls back to a `networkctl`-parsing
   helper (`leases.php`) on builds without it. Manual add-by-address is always available.
   Registering a controller is `POST /api/proxies/{ip}?Description=…`; core merges current
   leases into the proxy file on every write.

8. **Controller addressing is the operator's choice, not DHCP-only.** Falcon and similar gear
   often dislike DHCP, and many builders want deterministic addresses, so Step 2 offers three
   modes: **static (default)** — `DHCPSERVER=0`, the operator sets fixed IPs on each controller;
   **automatic** — DHCP server with a pool; **automatic with reservations** — DHCP with MAC→IP
   pins (core's `Leases` map). The player's `eth0` is **always** static at `.1` regardless of
   mode (it owns the gateway / proxy / rescue address). Step 1 therefore classifies "already a
   show network" on *eth0 being static*, not on the DHCP server being on, so a static-mode
   setup re-reads as edit rather than greenfield. In static mode, discovery is manual add-by-IP.

9. **"Controllers reach the internet" is a gated opt-in, wired on the uplink.** Core's masquerade
   rule is `nft … oif <interface-with-IPFORWARDING=2> masquerade` and `net.ipv4.ip_forward` is a
   global sysctl, so NAT for the show subnet has to live on the **uplink (wlan0)**, not eth0.
   The option therefore sets `IPFORWARDING=2` on `wlan0` and only unlocks when wlan0 is being
   rewritten with credentials (so it can never be half-wired); `eth0` never NATs. **DNS is a
   sub-option of internet access** (it's meaningless without it) and writes the global
   `config/dns`, which is the only lever core exposes for the show DHCP server's `EmitDNS`.
   Isolated with no DNS is the default — the common, safe case.

10. **mDNS reflector** (`mdns.php`) relays `.local` resolution between the home and show segments
    by toggling Avahi's `enable-reflector` in `/etc/avahi/avahi-daemon.conf` and restarting the
    daemon. This is the one setting outside the REST API; the PHP web user is `fpp`, which has
    passwordless sudo (the same mechanism core uses, e.g. `cape.php`), and the write is bounded to
    a fixed file and literal `yes`/`no`. Core does not currently manage this, which makes it a
    clean thing for core to absorb later. Default on for a fresh setup.

11. **Validated live (2026-12-02) on `192.168.0.106`:** running the wizard brought the show network
    up (`wlan0` home + `eth0` 172.16.1.1), two real controllers pulled DHCP leases and
    auto-registered as proxies, and the mDNS-reflector enable/disable path was confirmed reversible.
    The end-to-end mechanism works on real hardware.
