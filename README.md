# fpp-ShowNetworkSetup

**Show Network Setup** &mdash; a guided, *recoverable* wizard for standing up an FPP
**Show Network**: your show controllers on their own private wired segment behind the
player, with your home WiFi still reachable for the UI.

> ⚠️ **Beta / under active testing.** The full five-step wizard is implemented
> (detect → home Wi-Fi → show subnet → safe apply → controllers + rescue card).
> It has been validated read-only against a live FPP 10.5 dual-NIC box; the
> network-changing steps are being tested on real hardware. Use on a test player
> first. See [`docs/DESIGN.md`](docs/DESIGN.md) for the full design.

☕ Support: buymeacoffee.com/jm9pwtesct

---

## What problem this solves

FPP is usually set up one of two ways:

- **Flat network** &mdash; the player and every controller are clients on your home LAN.
  Simple, but show traffic shares the home WiFi.
- **Show Network (proxied / dual-NIC)** &mdash; `wlan0` joins your home WiFi (so you can
  reach the UI), while `eth0` runs a private wired segment for the controllers, with the
  player acting as their gateway + DHCP server and reverse-proxying their web UIs.

The Show Network is the better setup, but standing it up by hand spans several screens and
one wrong step during the interface switch can **lock you out of the device**. This wizard
makes it a guided, step-by-step operation that is safe against self-lockout.

## Recoverable by design

The most common support case is "I set FPP up a year ago, my home router/ISP changed, and
now I can't reach the device." A Show Network built by this wizard is designed to survive
that, with several independent access nets:

- **Access by name** &mdash; `http://fpp.local`, so a changed home IP range doesn't matter.
- **`wlan0` always DHCP** &mdash; a router swap just re-leases.
- **Backup SSID = your phone hotspot** &mdash; a fallback network you carry with you.
- **A wired rescue door** &mdash; plug a laptop into the show switch and it auto-gets an
  address and reaches the player at its fixed show-network IP, even when the Pi's own
  hotspot fallback isn't available on your radio.
- **A printable "Show Network card"** with the rescue address, backup SSID, and more.

## How it works

The wizard drives **FPP core's own network and proxy REST APIs** &mdash; it does not add any
privileged networking code of its own. That keeps it low-risk and makes it a clean candidate
to eventually fold into FPP core.

## Requirements

- **FPP 10.x or newer.** The wizard feature-detects the required APIs and tells you if your
  build is too old. (Exact minimum version to be confirmed during testing.)

## Install

Install from **FPP &rarr; Plugins** using this repository URL, or clone into your plugins
directory. Then open **Plugins &rarr; Show Network Setup**.

## License

[PolyForm Noncommercial License 1.0.0](LICENSE) &mdash; free for noncommercial use.

## Author

Nick Scilingo ([FocusedOnSound](https://github.com/focusedonsound))
