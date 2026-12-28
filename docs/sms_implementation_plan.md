# SMS Implementation Plan — JC Fitness

Status: **fully working, confirmed with a real delivered SMS on 2026-09-25.** `PHILSMS_API_TOKEN` is live in `.env`, the endpoint bug (docs said `app.philsms.com`, the real account uses `dashboard.philsms.com`) is fixed, and `PHILSMS_SENDER_ID=PhilSMS` (the account's free, pre-approved default sender ID — see below) sends real texts successfully. `enable_sms_notifications` is left off (default `0`) between tests so nothing fires unintentionally — flip it on in Settings whenever ready to go live for real.

**Sender ID note:** a custom sender ID like `JCFITNESS` needs to be requested via the dashboard's Sender ID page and may involve a fee/approval wait (the page has a visible Price column) — untested, avoided for now. The account already has an **active, ₱0, non-expiring default sender ID literally named `PhilSMS`**, which is what's actually configured and confirmed working. Only switch `PHILSMS_SENDER_ID` to something custom if you specifically want a branded sender name and are fine with whatever that costs/requires.

Last reviewed: 2026-09-25. Chosen gateway: **PhilSMS** (switched from an earlier iTexMo choice — see §1).

## What's actually implemented (2026-09-25)

- `includes/functions.php` — `sendSMS()`, `philSmsSendRaw()`, `normalizePhoneNumber()`. The gateway call is a direct PHP cURL POST (no Composer package — composer isn't installed on this machine — so none was added; this isn't a real limitation here since PhilSMS's REST contract is simple enough to call directly).
- `includes/config.php` / `.env.example` — `PHILSMS_API_TOKEN`, `PHILSMS_SENDER_ID`, `SMS_API_KEY`, `SMS_FAKE_MODE` all added, `.env`-driven.
- `cron/payment_reminders.php`, `cron/membership_expiry_notices.php` — SMS fires alongside the existing email send, second `notifications` row per send, verified end-to-end against real DB data in fake mode (12/12 sends logged correctly).
- `member/profile.php`, `trainer/change_password.php` — SMS is an additive second channel for password-change codes.
- `includes/auth.php` — SMS added as a second channel for login 2FA (`sendTwoFactorCodeEmail()`); still gated by `require_2fa` (default off).
- `project_manager/communications.php` — SMS channel enabled in the broadcast tool (PHP send loop + HTML checkbox + JS, including a live character/segment counter in the preview).
- `brand_ambassador/members.php` (termination) — SMS mirror added. **Rejection** (`brand_ambassador/approve_members.php`) was deliberately reverted to **email-only** per an explicit later decision — keep it that way unless asked again; the membership contract email (`auth.php::sendMembershipContractEmail()`) was never in scope for SMS at all (full legal T&Cs text, not something to compress into a text).
- `api/notifications.php`'s `send_sms` action now actually calls `sendSMS()` instead of silently marking rows Sent.
- Verified locally: `normalizePhoneNumber()` against 9 input variants, the disabled/credential-blank/fake-success/fake-failure gates in `sendSMS()`, and a full cron run with `SMS_FAKE_MODE=1` confirming `notifications` rows land with `notification_type='SMS'` correctly.

---

## 1. Decision summary

- **Gateway: PhilSMS** (`https://philsms.com/`, dashboard/docs at `https://app.philsms.com/developers/documentation`). Switched from an earlier iTexMo pick for two reasons: (a) iTexMo's cheapest package requires a **₱500 minimum** purchase, while PhilSMS has **no minimum top-up at all** — load any amount and pay per SMS; (b) PhilSMS publishes a real, confirmed REST API contract, whereas iTexMo's had to be reverse-engineered from unofficial community wrappers. Both lower cost risk and lower implementation risk pointed the same direction.
- **Price:** ₱0.35/SMS. Compared: Semaphore ₱0.56 (also no minimum), BulkSMS.com.ph ₱0.42–0.48 (₱480 minimum for 1,000 SMS), iTexMo as low as ₱0.15 but only at its Branded tier plus a ₱500 minimum, Twilio ~₱14, Plivo ~₱4.80. PhilSMS wins on both axes for this project's scale.
- **Confirmed API contract** (endpoint verified directly against the real account dashboard on 2026-09-25 — third-party docs had pointed at the wrong subdomain, see below):
  ```
  POST https://dashboard.philsms.com/api/v3/sms/send
  Headers: Authorization: Bearer {PHILSMS_API_TOKEN}
           Content-Type: application/json
           Accept: application/json
  Body:    {"recipient":"639XXXXXXXXX","sender_id":"JCFITNESS","type":"plain","message":"..."}
  Success: {"status":"success","data":"..."}
  Error:   {"status":"error","message":"..."}
  ```
  `recipient` wants the number as `639XXXXXXXXX` — country code, no leading `0`, no `+`. `sender_id` is alphanumeric, max 11 characters (`JCFITNESS` is 9, fits). **Note:** the initial implementation used `app.philsms.com` based on third-party docs — the real account dashboard shows the API base as `dashboard.philsms.com` instead. Fixed in `philSmsSendRaw()` once the real account existed; this is exactly the kind of small, contained fix the seam-function design was meant to absorb.
- **Estimated volume at this gym's current size** (queried from the live DB: 1,000 members, 553 Active, 1,009/1,015 users with a phone on file): roughly **1,500–2,500 SMS/month** if payment reminders + expiry notices mirror what the two existing email cron jobs already do. At ₱0.35/SMS that's **≈₱525–₱875/month (~$9–$16)**. Messages over ~153 characters bill as 2+ segments (confirmed for Semaphore; treat as the safe default assumption for PhilSMS too until confirmed) — keep templates short (see §6) or the estimate roughly doubles.

---

## 2. Architecture (as built)

- **One seam function, `philSmsSendRaw()`**, is the only place that knows the gateway's HTTP contract. `sendSMS()`, `normalizePhoneNumber()`, and every caller (cron jobs, password-change flows, 2FA, broadcast tool, status notices) are gateway-agnostic — this is what made the iTexMo→PhilSMS switch a ~15-minute edit instead of a redo. If the gateway ever changes again, only `philSmsSendRaw()` and the two `PHILSMS_*` constants need to change.
- `normalizePhoneNumber()` always returns the app's own canonical `09XXXXXXXXX` form (matches the client-side `pattern="[0-9]{11}"` used everywhere) — the gateway-specific `639XXXXXXXXX` conversion happens at the very end of `philSmsSendRaw()`, not in the shared helper.
- `sendSMS()` gates: `isSMSEnabled()` (the `enable_sms_notifications` setting, default off) → phone normalizes → (unless `SMS_FAKE_MODE` is set) `PHILSMS_API_TOKEN` isn't blank → dispatch. Mirrors `sendEmail()`'s fail-safe shape in `includes/mailer.php`.
- `SMS_FAKE_MODE` (`.env`, dev-only): `'1'` fakes every send as successful, `'fail'` fakes failure, both logged via `error_log()` — lets every caller's Sent/Failed branch be exercised without real credentials or spending real credits. Leave unset in production.
- Every SMS send (success or failure) gets its own `notifications` row (`notification_type='SMS'`) — never repurposing an existing Email/In-App row, since a row's type can only hold one value.
- Message templates kept ≤150 characters where practical (see §6) to avoid multi-segment billing.
- `communications.php` broadcasts are batched (15 per pause, 1 second between batches) as a conservative default until PhilSMS's actual rate limit is confirmed.

---

## 3. What still needs doing (Phase 0 only — all code is done)

1. Sign up at PhilSMS, load any starting amount (no minimum).
2. Register/confirm a sender ID (`JCFITNESS` is the current default in `config.php` — change via `PHILSMS_SENDER_ID` in `.env` if a different name is wanted).
3. Get the account's Bearer API token from the dashboard, put it in `.env` as `PHILSMS_API_TOKEN`.
4. **Send one real test text to a real phone before enabling anything else** — confirms `philSmsSendRaw()`'s request/response handling matches the live account. If it needs a fix, it's contained to that one function.
5. Flip `enable_sms_notifications` on in Settings once step 4 works. Everything else (cron reminders, password-change codes, 2FA, broadcast tool, termination notice) starts working automatically — no further code changes needed.

---

## 4. Deliberately out of scope

- **Membership rejection notice** (`brand_ambassador/approve_members.php`) — email-only by explicit decision. Do not re-add SMS here without being asked again.
- **Membership contract email** (`auth.php::sendMembershipContractEmail()`) — full legal T&Cs text, never a fit for SMS.
- **Welcome/account-setup emails** (`project_manager/members.php`, `trainers.php`, `branches.php`) and **forgot-password** — all carry a clickable link, which SMS can't reproduce the same way. Would need a redesign to a code-based flow to support SMS, not a drop-in call — not part of this implementation.

---

## 5. Message templates (kept short to avoid multi-segment billing)

- **Payment reminder:** `"JC Fitness: Php {amount} due for {plan} on {date}. Please pay on time to avoid suspension."`
- **Overdue:** `"JC Fitness: Your payment for {plan} is overdue. Please settle at your branch to keep your account active."`
- **Expiry warning:** `"JC Fitness: Your membership expires on {date}. Renew to keep training with us!"`
- **Expiry urgent (tomorrow):** `"JC Fitness: Your membership expires TOMORROW ({date}). Renew now to avoid interruption."`
- **Expired:** `"JC Fitness: Your membership has expired. Renew anytime to continue training with us."`
- **Password-change / login 2FA code:** `"JC Fitness verification code: {code}. Expires in 15 minutes. Didn't request this? Ignore this text."`
- **Termination notice:** `"JC Fitness: Your membership has been terminated. Contact your branch for questions."`
- **Admin broadcast:** truncated to ~150 chars of the announcement title+body, suffixed with `" Check the app for details."`

---

## 6. Verification already done locally (no real credentials needed)

- `normalizePhoneNumber()` checked against 9 input variants (`09...`, `+639...`, `639...`, dropped leading 0, dashes/spaces, too short, blank, letters-only, landline-shaped) — all correct.
- `sendSMS()`'s four gates (disabled / invalid phone / credential-blank / fake-mode) each independently confirmed via a throwaway CLI script.
- Full run of both cron jobs with `SMS_FAKE_MODE=1` against live DB data — `membership_expiry_notices.php` matched 12 real qualifying members, sent 12 fake SMS successfully, and logged 12 correctly-typed `notifications` rows (`notification_type='SMS'`, `status='Sent'`, matching `reference_type`).
- Note from that same run: it also exercised the pre-existing (unmodified) email logic, which really did send email via live SMTP — worth remembering before re-running these cron scripts against seed data that might contain real addresses.
