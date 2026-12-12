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

## Server mode (implemented in `../wallet-server`)
The same file is served by the PHP server at `/admin` (from `wallet-server/private/admin.html`;
`node src/build.mjs` writes both). The server injects `window.WALLET_API`; the page then logs in with
the admin key (`X-Admin-Key`, kept in sessionStorage) and uses the API below instead of localStorage.

| Purpose | Request |
|---|---|
| Everything for the page | `GET /api/state` → `{settings:{clinicName,baseUrl,program,platforms,status}, patients:[...], events:[...], behavior:{thresholds,funnel,segments,notify,appointments,patients:{id:{segment,daysSinceVisit,linkOpened,...}}}}` (behaviour is computed over the full tables) |
| Create patient | `POST /api/patients` `{name,phone}` → `{patient:{id,name,phone,cardCode,installUrl,pass,platform,visits,stamps,redeemed,completion,treatmentDoneAt,completionsRedeemed,nextApptAt,...}}` |
| Delete / set appointment | `DELETE /api/patients/:id`, `PATCH /api/patients/:id` `{nextApptAt}` |
| New install link | `POST /api/patients/:id/reissue` |
| Redeem stamps reward | `POST /api/patients/:id/redeem` |
| Treatment-completion gift | `POST /api/patients/:id/complete`, `.../complete/redeem`, `.../complete/cancel` (400 on a wrong state) |
| Check-in scan | `POST /api/checkin` `{code}` (the card code, never the install token) |
| Visit without the card | `POST /api/patients/:id/visit` |
| Follow-up log | `POST /api/patients/:id/contact` `{channel: call\|whatsapp, outcome: booked\|no_answer\|declined\|message_sent}`; `declined` sets do-not-contact; `POST .../contact/allow` undoes it |
| Send notification | `POST /api/notifications` `{patientIds:[], message, winback?}` → per patient `sent / failed / no_card / unconfigured / opted_out` (`winback` logs a Wallet contact for each one actually sent) |
| Program | `PUT /api/program` `{stampsPerVisit,rewardAt,rewardText,cooldownHours,completionRewardText,overdueDays,lostDays}` (missing keys keep their saved value) |
| Google class (once) | `POST /api/google/setup-class` |

Requirements on the real side: Apple Developer account (Pass Type ID + certificate), Google Wallet
issuer account + service account, public HTTPS domain. Keep notification text generic (it shows on the lock screen).
