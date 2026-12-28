# reCAPTCHA (Bot Protection) — JC Fitness

Status (2026-10-15): **live on jcfitness.site with the real v3 key** (jcfitness.site, www and localhost are on it). Since 2026-10-15, **Google's public v2 test keys are ignored.** Before that they showed a red "for testing purposes only" line and let everyone through. Without real v2 keys, the fallback is the **built-in check** (see "Built-in check" below), which needs no keys and works on any domain. Real v2 keys are now optional: add them only to use Google's checkbox instead.

**2026-10-24: real v2 checkbox keys added.** The key is labeled "JC Fitness – checkbox (v2)" and its domains are jcfitness.site and localhost. With it, Google's own checkbox replaces the built-in one. It's in the laptop `.env`; the server `.env` needs the same two lines. The site key has a capital **I** in `…BIyn8kTn`; Google's console font draws it like a lowercase l, so copy it, don't retype it.

## What you need

1. **A Google account the gym controls.** Whoever owns it owns the keys.
2. **Two reCAPTCHA keys.** Create both at <https://www.google.com/recaptcha/admin/create>:

   | Key | reCAPTCHA type to choose | What it does here |
   |---|---|---|
   | 1 | **Score based (v3)** | Invisible check on every protected submit. Most people never see anything. |
   | 2 (optional) | **Challenge (v2) › "I'm not a robot" Checkbox** | Replaces the built-in fallback with Google's checkbox, shown only when key 1 isn't sure. Stronger against determined bots (Google's risk analysis + image puzzles). Without it, the built-in check is used. |

   **Click by click** (signed in to the gym's Google account):
   1. Open <https://www.google.com/recaptcha/admin/create>.
   2. **Label:** `JC Fitness – invisible (v3)`.
   3. **reCAPTCHA type:** **Score based (v3)**.
   4. **Domains:** type your live domain (e.g. `jcfitness.site`; host only, no `https://` or `/JC`; `www.` is covered automatically) and press Enter. Then add `localhost` the same way, for testing on this computer.
   5. If a Google Cloud project field appears, keep the one it suggests; Google creates it automatically.
   6. Tick **Accept the reCAPTCHA Terms of Service**, then **Submit**.
   7. The next page shows **Copy site key** and **Copy secret key**. These are `RECAPTCHA_V3_SITE_KEY` and `RECAPTCHA_V3_SECRET_KEY`.
   8. Open the create page again for the second key. **Label:** `JC Fitness – checkbox (v2)`. **Type:** **Challenge (v2)**, then **"I'm not a robot" Checkbox**. Don't pick "Invisible reCAPTCHA badge" or "Android". Add the same domains, then Submit.
   9. Copy that pair into `RECAPTCHA_V2_SITE_KEY` and `RECAPTCHA_V2_SECRET_KEY`.

   Good to know:
   - **Testing from a phone or another PC without a domain:** use the free name `<your PC's IP with dashes>.nip.io`. On 2026-10-07 this PC was `192.168.254.112`, so `http://192-168-254-112.nip.io/JC`. It points at the PC, works on the same Wi-Fi, and costs nothing.
     - Add that name to **both** keys' Domains. Google won't accept a bare IP.
     - Until it's added, that address shows the checkbox dialog on every protected form.
     - Once real v2 keys replace the test pair, a bare IP stops working. Use the nip.io name instead.
     - If the router gives the PC a new IP, add the new name too (or reserve the IP in the router).
     - Google Sign-In only works on `localhost` or HTTPS, so test email/password sign-in on the phone.
   - **No domain yet?** Create both keys with only `localhost` and open the site at `http://localhost/JC`. When the domain exists, open <https://www.google.com/recaptcha/admin>, pick each key, click the gear (Settings), add the domain under **Domains**, and **Save**. Same keys, no `.env` or code change. (Or create a separate pair for the live server's `.env`.)
   - Don't turn off domain verification to work around a missing domain. Google warns the key "could be taken and used by anyone".
   - Domain changes can take up to 30 minutes to apply.
   - Google may not accept a bare IP address (`127.0.0.1`, a LAN IP for phone testing). Test real keys through `http://localhost/JC`.
   - Leave domain verification ("Verify the origin of reCAPTCHA solutions") turned on. This app relies on Google's domain check.
   - **If the link opens Google Cloud instead** (console.cloud.google.com › Security › reCAPTCHA):
     - Go to **Keys › Create key**: Display name, Application type **Web**, the domains.
     - For the checkbox key, open **Next step** and turn on **Will you use challenges?** Easy means less friction; Hard means stronger protection.
     - **Create key.** The site key is shown on the key's page. For the secret, open the key › **Integration** tab › **Use legacy key**. That "legacy secret key" is the one this app needs.
3. **Fit within Google's free quota.** Google's free tier (Essentials) covers **10,000 checks a month per organization**. Google's tier table lists the billing-card requirement under the paid tier, not the free one. Each protected submit uses one check, or two if the checkbox appears. A gym's sign-ins and sign-ups are far below that. Over 10,000 a month, Google's paid tier is a flat $8/month up to 100,000 (as listed in October 2026).
4. **Put the keys in `.env`.** This replaces the test keys:
   ```
   RECAPTCHA_V3_SITE_KEY=...      # key 1, site key
   RECAPTCHA_V3_SECRET_KEY=...    # key 1, secret key
   RECAPTCHA_V2_SITE_KEY=...      # key 2, site key
   RECAPTCHA_V2_SECRET_KEY=...    # key 2, secret key
   ```
   Site keys are public; they appear in the page source. Secret keys must stay on the server, so never commit or share `.env`.
5. **Check that the server can reach Google.** PHP needs cURL with a CA bundle. XAMPP already has it (`curl.cainfo = C:\xampp\apache\bin\curl-ca-bundle.crt`). Outbound HTTPS to `www.google.com` must not be firewalled. To test, run from the project folder:
   ```
   C:\xampp\php\php.exe -r "require 'includes/recaptcha.php'; print_r(jcCaptchaSiteVerify(RECAPTCHA_V3_SECRET_KEY, str_repeat('x', 40)));"
   ```
   The expected result is `[reachable] => 1` and `[success] =>` with `invalid-input-response`. That means Google answered and rejected the fake token, which is correct. If you get `[reachable] =>` (empty), the server can't reach Google.
6. **Confirm in the app.** Open **PM › Settings › Security › Bot protection**. The badge should read **On** and the invisible check **Connected**. The checkbox fallback shows **Connected** (Google v2) or **Active** (built-in).
7. **Privacy notice: done 2026-10-02.**
   - **Where:** the gym's Privacy Policy is the sign-up step 6 "Privacy Policy" modal. Its text lives in `includes/privacy_policy.php` (`jcPrivacyPolicyHtml()`, moved out of `login.php` on 2026-10-07); edit it there. The T&C in `terms_versions` has no privacy section. It now has section **9. Bot Protection (Google reCAPTCHA)**, using the disclosure Google's reCAPTCHA terms ask for: device and browser data go to Google; used to improve reCAPTCHA and for security, not for personalized ads; a cookie may be stored.
   - **Date:** "Last updated" is now October 2026.
   - **Notice:** every protected form also shows Google's required notice with links (see "Notice" below).
   - **Gap:** the policy is only reachable from inside sign-up. Consider linking it publicly, e.g. from the homepage footer.
8. **Content Security Policy.** The site sets no CSP today. If one is added later, allow:
   - `script-src`: `https://www.google.com`, `https://www.gstatic.com`, `https://www.recaptcha.net`
   - `frame-src`: `https://www.google.com`, `https://www.recaptcha.net`

### Deploy checklist

- [x] The live domain is on both keys: jcfitness.site, www and localhost (checked with Google 2026-10-24).
- [ ] The server `.env` (`domains/jcfitness.site/.env`, one folder above public_html) has the real v2 pair. The laptop `.env` has it since 2026-10-24.
- [x] The real v3 key is in the **production** `.env` (2026-10-15). Google's v2 test keys there are ignored; the built-in check is the fallback.
- [x] `APP_ENV=production` is set. This also disables `RECAPTCHA_FORCE_CHALLENGE`.
- [x] The live server reaches Google (2026-10-24): a fake token there got the checkbox, not the "unreachable, allowed" path.
- [x] Bot protection is **On** with **Balanced** sensitivity (2026-10-24: the live verify endpoint answers with a 200k built-in puzzle).
- [x] The privacy notice mentions reCAPTCHA (section 9 of the sign-up Privacy Policy, 2026-10-02).
- [ ] One real sign-in in a private window works with no dialog, and so does one homepage inquiry. This needs a person; a headless browser scores 0.3.

**Live check, 2026-10-24** (headless Edge on jcfitness.site, nothing submitted):
- The notice shows under all four protected forms (sign in, sign-up email code, forgot password, homepage inquiry), with both Google links. Google's badge exists but is hidden.
- The homepage loads Google only once the inquiry form scrolls near.
- A real v3 token passed Google's check: hostname `jcfitness.site`, action `login`, score 0.3. That is below Balanced (0.5), so the built-in checkbox opened; ticking it returned `success`.
- A login POST with no pass is refused with *"The security check didn't go through…"* before any account lookup.

## What is protected

| Form | Where it runs | Action name | What it stops |
|---|---|---|---|
| Sign in | `login.php` (`#loginForm`) | `login` | Password guessing / credential stuffing (on top of the existing IP + account lockout) |
| Sign-up email code | `login.php` step 1 → `ajax/send_registration_otp.php` | `signup_otp` | Spraying verification emails at any address. **Every send is checked, including Resend**, because the old cooldown only applied per session and address. |
| Forgot password | `forgot_password.php` | `forgot_password` | Reset-email flooding |
| Homepage inquiry | `index.php` `#inquiryForm` (Jack's hand-off fills the same form) | `inquiry` | Spam rows in `contact_inquiries` and spam BA notifications |

These are deliberately **not** checked. Each is already gated by something a bot can't fake:
- **Google sign-in / sign-up:** Google verifies the person.
- **Final registration submit:** it needs an email already verified by the protected code step, or a Google identity.
- **2FA code entry:** it needs the right password first.
- **`reset_password.php`:** it needs the emailed token.
- **"Connect Google" password confirm:** it needs a Google login first.
- **Staff and member pages:** they need a login.

## How it works

1. A person submits a protected form. `assets/js/jc-captcha.js` gets an invisible v3 token from Google and posts it to `ajax/captcha_verify.php`.
2. The server checks the token with Google (`includes/recaptcha.php`). If the score is high enough, it stores a **pass** for that one action in the session. The pass is single use and expires after 2 minutes. The form then submits normally.
3. If the score is too low (or Google's script couldn't run), the server answers "challenge". The **Quick security check** dialog then opens with the checkbox: Google's (real v2 keys) or the built-in one (no v2 keys). The answer is checked on the server, and the form continues by itself.
4. The real handler calls `jcCaptchaConsume('<action>')` before doing anything. With no valid pass it refuses with *"The security check didn't go through. Please refresh the page and try again."* A bot that skips the browser step gets nothing.
5. After a solved checkbox, the session is trusted for **10 minutes / 3 more protected steps**. A person who just proved themselves isn't asked again on the next step.

**Which keys decide the behaviour:**

| Keys in `.env` | Behaviour |
|---|---|
| v3 + real v2 (**since 2026-10-24**) | Invisible for most people; Google's checkbox only when Google isn't sure |
| v3 only (the live site from 2026-10-15 to 10-24; Google's v2 test keys count as none) | Invisible for most people; the **built-in** checkbox when Google isn't sure, or when Google's script is blocked or the domain isn't on the key |
| real v2 only | Google's checkbox dialog on every protected submit |
| none (or only Google's test keys) | Off. Nothing loads; the forms work exactly as before. |

### Built-in check (no v2 keys)

- **What the person sees:** the same dialog with a JC-branded "I'm not a robot" box. Tick → *Verifying…* with a thin progress bar → green tick *Verified* → the form continues. No image puzzles. It uses the keyboard (Space/Enter) and works on phones as a bottom sheet, down to 320px.
- **How it works:** proof of work, the same idea as ALTCHA. The server (`jcCaptchaPowIssue()`) picks a random salt and a secret number in 0…max, keeps the number in the session and sends `SHA-256(salt + number)`. The browser tries numbers until the hash matches. It starts solving as soon as the dialog opens, so it's usually done by the time the box is ticked. The server compares the answer (`jcCaptchaPowCheck()`).
- **Rules:** one answer per puzzle (right or wrong), bound to its action, expires after 10 minutes. A wrong or expired answer gets a fresh puzzle and *"That didn't work / That check expired. Please tick the box again."* A solve earns the same 10 min / 3-step trust window as Google's checkbox.
- **Work per check (PM sensitivity):** max = 100k (Relaxed) / **200k (Balanced)** / 400k (Strict); on average half of that. Measured on 2026-10-15: the solver does ~450k hashes/s in Edge on this laptop, so Balanced averages ~0.25s there; expect ~1s on a budget phone.
- **Honest limits:** every bot attempt costs CPU time, and simple scripts that don't run JavaScript get nothing. A determined bot can still compute the hashes natively, in about 10–20 ms per attempt. Google's v2 checkbox is stronger, so add real v2 keys if bots ever get through. Login and OTP also keep their own rate limits.
- **Works without Google:** it needs nothing from google.com, so visitors with ad or tracker blockers can still sign in. Before 2026-10-15 they got "Security check couldn't load".
- **Code:** server in `includes/recaptcha.php` (`JC_CAPTCHA_POW_MAX`, `jcCaptchaPowIssue()`, `jcCaptchaPowCheck()`, `pow_id`/`pow_number` in `jcCaptchaVerifyRequest()`); browser in `assets/js/jc-captcha.js` (`sha256Short()`, `solvePow()`, `showOwnCheck()`, `tickOwn()`); styles `.jcc-own*` in `assets/css/jc-captcha.css`. The solver is plain JS on purpose: `crypto.subtle` doesn't exist on plain-HTTP LAN addresses (nip.io).

**Sensitivity** (PM › Settings › Security) is the minimum v3 score before the checkbox is skipped:
- Relaxed: 0.3
- **Balanced (default): 0.5**, Google's recommended starting point
- Strict: 0.7

Stricter stops more bots but shows the checkbox to more real people.

**When something fails:**
- **The server can't reach Google:** the request is **allowed** and `reCAPTCHA: siteverify unreachable…` goes to PHP's error log. A bot can't cause that outage, and the forms keep their own rate limits.
- **The visitor's browser can't load Google** (offline, ad blocker): `www.recaptcha.net` is tried automatically. If that also fails, the dialog says *"Security check couldn't load"* with **Try again**.
- **JavaScript is off:** protected forms are refused. reCAPTCHA needs JavaScript.

**UI:**
- The dialog is a centered card on desktop and a bottom sheet on phones.
- While Google's widget loads, a skeleton the same shape stands in for it.
- It has success, problem and expired states, focus trapping, Escape to cancel, and reduced-motion support.
- Clicking the backdrop does **not** close it. Clicking away from Google's image puzzle lands there, and that shouldn't cancel a sign-in.
- The login button reads *VERIFYING* during the check, then *SIGNING IN*.

**Notice:** Google's floating badge is hidden. Google allows that only if every protected form shows its notice, which `jcCaptchaNotice()` prints under each submit button: *"This site is protected by reCAPTCHA and the Google Privacy Policy and Terms of Service apply."* Don't remove one without the other.

## Files

| File | Role |
|---|---|
| `includes/config.php` | The four `RECAPTCHA_*` keys and `RECAPTCHA_FORCE_CHALLENGE`, read from `.env` |
| `includes/recaptcha.php` | Everything server-side: settings, Google call, decision logic, passes, page assets, notice |
| `ajax/captcha_verify.php` | The endpoint the browser asks. No CSRF on purpose: it only grants a pass to the caller's own session, after Google confirms. |
| `assets/js/jc-captcha.js` | `JcCaptcha.verify(action)` / `JcCaptcha.submit(form, action, setBusy)`, the dialog, and the built-in check's solver |
| `assets/css/jc-captcha.css` | The dialog, the built-in checkbox (`.jcc-own*`) and the form notice |
| `login.php`, `forgot_password.php`, `index.php`, `ajax/send_registration_otp.php` | Protected forms: `jcCaptchaAssets()` in `<head>`, `jcCaptchaNotice()` under the button, `jcCaptchaConsume()` in the handler |
| `project_manager/settings.php` | Security › Bot protection card: on/off, sensitivity, key status. Stored as `recaptcha_enabled` / `recaptcha_sensitivity` in `settings`; no migration needed. |

**Adding a new protected form:**
1. Add its action name to `JC_CAPTCHA_ACTIONS` (letters and `_` only).
2. Echo `jcCaptchaAssets()` in the page's `<head>` and `jcCaptchaNotice()` under the button.
3. Run `JcCaptcha.verify('<action>')` (AJAX) or `JcCaptcha.submit(form, '<action>', setBusy)` (classic POST) before sending.
4. Call `jcCaptchaConsume('<action>')` in the handler before it acts.

## Testing

- **Google's test keys** (`6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI` / `6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe`): **ignored since 2026-10-15** (treated as no v2 keys). They can stay in `.env` harmlessly; the PM card notes it. Google has no v3 test keys; v3 needs real keys with the domain added.
- **`RECAPTCHA_FORCE_CHALLENGE=1`** in `.env`: with real keys, always shows the checkbox after the invisible check, so the fallback dialog can be tried. Ignored when `APP_ENV=production`.
- **Verified 2026-10-15 (built-in check):**
  - 40 decision-logic checks across five key setups: today's live keys, real v2, v2 only, test keys only, v3 only.
  - Headless Edge against an isolated scratch copy with the real v3 key:
    - the solver matches WebCrypto SHA-256 on 300 strings
    - tick → verified in about 0.7s, and the pass is single use
    - a tampered answer gets the message and a fresh box, and the second tick passes
    - Escape cancels with no pass
    - Space ticks the box
    - with Google blocked, the built-in check still appears and passes
    - layout checked at 1280, 390 and 320px
- **CLI test seam:** in a CLI script, set `$GLOBALS['jcCaptchaFakeVerify'] = fn($secret, $token) => [...]` to fake Google's answer. A web request can't set it.
- **Verified 2026-10-02:**
  - **Decision logic:** 40 checks across all four key setups plus "switched off" (a rolled-back settings row).
  - **Live HTTP endpoints, with zero DB writes:**
    - each protected handler refuses without a pass
    - a Google test-key check grants one
    - the pass is single-use
    - the trust window works
    - `GET` returns 405
  - **Real `siteverify` call from PHP:** about 0.5 s.
  - **Headless Edge screenshots:**
    - the dialog (checkbox, verified, connection-problem states)
    - the phone bottom sheet
    - each form's notice
    - the homepage lazy-load
    - the PM card

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Widget says **"ERROR for site owner: Invalid domain for site key"** | Add the domain you're browsing on to that key in the reCAPTCHA console. |
| **"Invalid key type"** | v2 and v3 keys are swapped in `.env`. |
| Checkbox shown to everyone even with v3 keys | `RECAPTCHA_FORCE_CHALLENGE=1` left on, sensitivity set to Strict, or a wrong v3 secret. Look for `Google rejected RECAPTCHA_V3_SECRET_KEY` in the PHP error log. |
| Every submit: "The security check didn't go through" | The page was opened before protection was switched on (refresh), or the browser blocks Google's scripts. |
| PHP error log: `siteverify unreachable` | The server can't reach `www.google.com`: firewall, DNS or CA bundle. Run the step 5 check. |
| Need it off **right now** | PM › Settings › Security › Bot protection › switch off, or blank the four keys in `.env`. |
