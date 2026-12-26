# ABCall Multi — Multi-Device Live Call Server & Android App

A self-hosted **multi-device live SIM calling server** (PHP 8 + SQLite) with a **dark-mode control dashboard**, **REST API**, and a **native Android app** (`ABCall Multi`) that lets each registered phone act as an independent live calling line.

> Created by **Amit Biswas** ([@amitbiswas8514](https://github.com/amitbiswas8514))

## Features

- **Zero-config PHP Server (`server/abcall/`)**: Works on shared hosting (Hostinger / cPanel), Apache, LiteSpeed, or Nginx + PHP-FPM.
- **First-Time Setup Wizard (`setup.php`)**: Automatically prompts you to create an admin password on first visit and locks itself permanently.
- **Live Call Dashboard (`index.php`)**: Dark-mode dashboard with live KPI cards, **Quick Live Dial**, **Calling Lines** grid (state, battery %, version), **Live & Recent Calls** table with **Hangup** buttons, and 4s auto-refresh.
- **Programmatic REST API (`api.php`)**:
  - `POST api.php?action=call` — dial a number (`device_id`, `phone`, optional `speaker: true`)
  - `POST api.php?action=hangup` — hangup / cancel a call (`id`)
  - `GET api.php?action=status&id=<id>` — live call state & duration
  - `GET api.php?action=calls` — filter calls by `device_id`, `status`, `limit`
  - `GET api.php?action=devices` — list all lines & live call status
- **Android Live Call App (`com.my.abcallmulti`)**:
  - Dark Material UI with `ONLINE` / `DIALING` / `RINGING` / `ACTIVE` / `STOPPED` status pill, live call indicator, `CALLS` / `FAILED` / `BATTERY %` tiles, tap-to-copy Device ID, and **End Current Call** button.
  - Real-time `TelephonyManager` state reporting (`dialing`, `ringing`, `active`, `ended` + duration).
  - Remote hangup support on Android 9+ (API 28+) via `TelecomManager.endCall()`.
  - HTTPS-only server URLs, 64-hex per-device tokens, and explicit user consent before starting.

## Quick Start

1. Upload and extract `abcall-server.zip` to your PHP 8.0+ host (with `pdo_sqlite`).
2. Open the server URL in your browser → create your admin password in `setup.php`.
3. Open **Devices & API Keys** → create a **Device Token** (and optional **REST API Key**).
4. Install `abcall-multi-v1.0-release.apk` on your Android phone(s).
5. Tap **Configure Server**, enter the HTTPS URL and 64-char device token, then tap **Start Live Call Service**.
6. Dial from the web dashboard or via `api.php?action=call`.

## REST API Example

```bash
curl -X POST "https://your-domain.example/abcall/api.php?action=call" \
  -H "Authorization: Bearer YOUR_64_HEX_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"device_id":1,"phone":"+919876543210","speaker":false}'
```
