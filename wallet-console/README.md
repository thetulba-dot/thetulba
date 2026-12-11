# Wallet Console (standalone demo)

Single file: `index.html`. No server, no internet, no dependencies (QR library is inlined, MIT).
Open it in a browser. Data is stored in that browser's `localStorage`.

**Demo mode:** nothing here creates a real Apple/Google Wallet card or sends a real notification.
Every "send" and every "added/removed card" button is a simulation and is labelled as such.
Use dummy patients only until it is connected to the real system.

## What works now
- Add patients (name + phone, duplicate check, XSS-safe rendering).
- Per-patient QR → `{baseUrl}/w/{token}` (token = 24 random chars; never the ID or phone). PNG download / print / copy link.
- Wallet-pass preview with a check-in barcode (the token). Typing/scanning the token in the check-in box logs a visit.
- Notification composer (templates, 120-char limit, lock-screen preview, privacy warning), per patient or to everyone with a card.
- Behavior view: card adoption %, removals, visits, notifications, event log.
- JSON backup export / import.

## Connecting later (backend-neutral contract)
The page keeps all state in one object (`db`) and persists with `save()`. To connect, replace
the data calls with HTTP calls to the endpoints below (any language/host). Not implemented yet.

| Purpose | Request |
|---|---|
| List / create patient | `GET/POST /api/patients` → `{id,name,phone,token,pass,platform,visits,...}` |
| Delete patient | `DELETE /api/patients/:id` |
| Wallet add page (QR target) | `GET /w/:token` → iOS: serve signed `.pkpass`; Android: redirect to Google Wallet "save" link |
| Apple PassKit web service | `POST/DELETE /v1/devices/:dev/registrations/:passType/:serial`, `GET /v1/devices/:dev/registrations/:passType?passesUpdatedSince=`, `GET /v1/passes/:passType/:serial`, `POST /v1/log` |
| Send notification | `POST /api/notifications` `{patientIds:[], message}` → updates the pass field that has `changeMessage` (Apple) / `addMessage` (Google) |
| Behavior events | `GET /api/events` (pass_added, pass_removed, visit, notification) |
| Check-in scan | `POST /api/checkin` `{token}` |

Requirements on the real side: Apple Developer account (Pass Type ID + certificate), Google Wallet
issuer account + service account, public HTTPS domain. Keep notification text generic (it shows on the lock screen).
