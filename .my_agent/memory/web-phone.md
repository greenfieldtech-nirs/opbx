# Web Phone

> **Last Updated**: 2026-11-22

Browser SIP phone (JsSIP) for the signed-in user's USER extension; the same component runs in the
Embedded Dialer (`frontend/src/embed/main.tsx`, config from `/embed/*`).

## Source map
| File | Purpose |
|------|---------|
| `frontend/src/components/WebPhone/WebPhone.tsx` | UA lifecycle, inbound/outbound calls, transfer, tabs; mounted once in `AppLayout` |
| `frontend/src/components/WebPhone/WebPhoneTabs.tsx` | Keypad / Recents / Settings (Settings hidden when embedded) |
| `frontend/src/components/WebPhone/SettingsView.tsx` | Settings tab: three switches, Save when dirty |
| `app/Services/WebPhoneConfigBuilder.php` | Config for SPA (`/v1/webphone/config`) and embed (`/embed/config`); includes `settings` |
| `app/Services/WebPhone/WebPhoneSettingsService.php` | Settings in the Cloudonix subscriber profile |
| `app/Http/Controllers/Api/WebPhoneSettingsController.php` | `PUT /v1/webphone/settings` (route `webphone.settings.update`, user-token only) |

## Settings (2026-11-22)
- Profile keys `webphone-auto-answer` (default false), `webphone-keep-alive` (true), `webphone-refresh-on-hangup` (true),
  stored as strings "true"/"false". Defaults written on config load when missing; Cloudonix down → defaults, no write.
- **Cloudonix subscriber PUT replaces the whole `profile`** (verified live 2026-11-22 on subscriber 248967); a PUT
  without `profile` keeps it. So writes GET + merge + PUT with msisdn/sipPassword/active (the sync's shape).
- Frontend keeps settings in their own state (not the config query): a config change restarts the UA.
  Auto-answer: 2 s timer on `incomingSession`; keep-alive: `ua.register()` every 60 s while `state === 'ready'`;
  refresh on hangup: `ua.register()` on session `ended`. Second inbound call while live is still 486 Busy.

## Re-register rate limit (2026-11-26)

- Cloudonix blocks a UA sending more than 6 REGISTERs/minute. `frontend/src/components/WebPhone/registerGuard.ts`: `REREGISTER_MIN_INTERVAL_MS` (60 s), `isRegisterSuccess` (2xx with CSeq method REGISTER), `watchRegisterSuccess` (wraps the JsSIP socket's `ondata` to timestamp every successful REGISTER, including silent refreshes; JsSIP emits `registered` only on a state change).
- `WebPhone.tsx`: `lastRegisteredAtRef` (survives UA rebuilds), `registeredRecently()`, `refreshAfterCall()` on both `ended` and `failed`; `handleReregister` returns silently when registered recently. Keep-alive (60 s interval) and JsSIP's own refresh timer are not gated.

## OPTIONS ping (2026-11-26)

- Setting `options_ping` (int seconds: 0 off, 30, 60; default 60), profile key `webphone-options-ping`. `WebPhoneSettingsService::OPTIONS_PING_INTERVALS`; `SETTINGS` default's type (bool/int) drives `parse()`/`write()` (only int setting). Request validates `Rule::in(OPTIONS_PING_INTERVALS)`.
- `WebPhone.tsx`: interval effect calls `ua.sendOptions('sip:<sip_domain>')`; `failed` with `originator !== 'remote'` (Request Timeout / Connection Error) and no live/ringing call → `setState('loading')` + `setInitNonce` (rebuild). Stale pings ignored (`uaRef.current !== ua`). Settings tab: RadioGroup "OPTIONS ping" (Off/30 s/60 s).
- Not verified against live Cloudonix: if Cloudonix never answers out-of-dialog OPTIONS to the domain, every ping times out and the phone reconnects each interval.

## G.722 only (2026-12-02)

- `frontend/src/components/WebPhone/codecs.ts`: `g722Only(sdp)` keeps G722/8000 (payload type 9 counts as G722 even without an rtpmap line) and telephone-event/8000 in each audio m-line, dropping other payload types and their rtpmap/fmtp/rtcp-fb lines; an audio section without G722 gets port 0. `offersG722(sdp)`.
- `WebPhone.tsx`: `handleSessionEvents` hooks `session.on('sdp', e => e.sdp = g722Only(e.sdp))`. JsSIP 3.13.9 emits 'sdp' for local SDP *after* setLocalDescription (so this changes only what goes on the wire) and for remote SDP *before* setRemoteDescription (so the browser can only pick G722). The newRTCSession handler declines an incoming INVITE whose body has no G722 with 488 (`event.request.body`; RTCSession has no public `request`). Never throw from the 'sdp' handler: for a received answer JsSIP calls it synchronously outside any promise.
- Checked in headless Chrome (two RTCPeerConnections, filter applied as JsSIP does): outbound-rtp codec is audio/G722/8000 both ways; Opus without the filter.
