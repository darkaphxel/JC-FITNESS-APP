# Demo data — seeding notes (capstone evaluation)

## How to run

All commands from `C:\xampp\htdocs\JC` with XAMPP's MySQL running.

| What | Command | Time |
|---|---|---|
| Seed (cleanup + 10 trainers + 1,000 members) | `C:\xampp\php\php.exe database\seeders\seed_demo.php` | ~11 min (~18 min the first time, while the ML cache fills) |
| Simulate only, write nothing | `C:\xampp\php\php.exe database\seeders\seed_demo.php --dry-run` | seconds |
| Verify (all checks, PASS/FAIL) | `C:\xampp\php\php.exe database\seeders\verify_demo.php` | ~2 min (`--quick` opens 100 PDFs instead of 2,000) |
| Remove all demo data (after the defense) | `C:\xampp\php\php.exe database\seeders\remove_demo.php` | ~1 min (`--drop-columns` also drops the `is_demo` columns) |

- The seeder and the remover both back up first: `backups/pre_seed_<date>_<time>.sql` plus `backups/pre_seed_<date>_<time>_files/` (uploads, member documents, proofs). The original, pre-cleanup backup is **`backups/pre_seed_20261008_194123.sql`** (restore with `mysql -u root jc_fitness_db < backups\pre_seed_20261008_194123.sql`).
- Safe to re-run: every run first removes the previous demo rows and their PDF/proof files, then seeds again. Same seed (`DEMO_SEED = 20261008`) → same people, histories and texts.
- `database/` is blocked from the web (`database/.htaccess`); the scripts refuse to run outside the CLI.
- The ML sentiment service (`ml/start_sentiment_service.bat`, port 5001) should be running when seeding. Its answers are cached in `database/seeders/cache/sentiment_cache.json`, so re-runs don't need to call it again.

## Demo logins

**Demo password for every seeded account (members and trainers): `JcDemo#2026`**

| Role | Login | Password |
|---|---|---|
| Project Manager (kept, user 1) | jcfitnessgym1@gmail.com | `password123` (temporary, set 2026-10-09) |
| Brand Ambassador, Main (kept, user 2) | dark.aphxel@gmail.com | `password123` (temporary, set 2026-10-09) |
| Brand Ambassador, Annex (kept, user 3) | daphxel@gmail.com | `password123` (temporary, set 2026-10-09) |
| Trainers (10) | e.g. mark.bautista@demo.jcfitness.test | `JcDemo#2026` |
| Members (1,000) | any `…@demo.jcfitness.test` | `JcDemo#2026` |
| Dark Aphxel (kept, member 22 / user 39) | jmgdeleon@kld.edu.ph | `password123` (temporary, set 2026-10-09) |

2026-10-09, before publishing: the four kept accounts got real emails (old ones were manager@jcfitness.com, supervisor.main@ / supervisor.annex@jcfitness.com, and dark.aphxel@gmail.com for the member). The member's linked Google sign-in was removed because that Google account now belongs to the Main Branch BA. `KEEP_MEMBER_EMAIL` in `lib/bootstrap.php` follows the member's new email. Backup of the old rows: `backups/users_pre_publish_20261009_081319.sql`. The login page's Demo Accounts list now shows only on localhost and fills the email only.

## Final verification (2026-10-08, `verify_demo.php`: 47/47 checks passed)

| Check | Result |
|---|---|
| Accounts | 1 PM, 2 BAs, 10 trainers (6 Main / 4 Annex), each with specialties + weekly hours |
| Dark Aphxel | kept: every related count identical to the pre-seed backup (12 attendance, 11 payments = ₱19,200, 29 sessions, 11 trainer ratings, 3 gym ratings, 1 program, 99 exercise logs, 12 weight logs, 7 notifications, 0 documents before and after) |
| Seeded members | 1,000 — Main 575 (57.5%), Annex 425 (42.5%) |
| By join year | 2023: 151 · 2024: 230 · 2025: 307 · 2026: 312 (Jan/Jun spikes, e.g. 2026: Jan 47, Jun 46 vs ~31/month) |
| Documents | 1,000 × 2 PDFs: "Registration form (submitted)" at sign-up (gym hours) + "Membership agreement (approved)" 5–240 min later the same day; all 2,000 files exist, open as 3-page PDFs, and contain the member's name + sign-up plan price (+ RFID on the agreement) |
| Email | 0 emails queued or sent; 0 pending Email/SMS notifications |
| Status | 695 active (69.5%) · 305 inactive / Expired (30.5%), set by the app's `auto_expire_memberships()` |
| Payments | 8,835 seeded (₱19,847,400): GCash 4,555 · Bank Transfer 2,856 · Debit Card 767 · Credit Card 657; 0 cash anywhere; 0 amounts ≠ plan price; 7,411 proofs on file; references unique; 7,208 back-to-back renewals + 627 after a gap |
| Revenue report | Reports › Revenue (2023-01-01 → today) = ₱19,866,600 = seeded ₱19,847,400 + Dark Aphxel ₱19,200; by-branch and by-plan totals match |
| Activity | 183,822 attendance rows, 8,984 sessions (7,374 completed, 568 no-show, 794 cancelled, 248 upcoming); 0 attendance/sessions/ratings outside a paid period; upcoming sessions only for active members; no double bookings; 695/695 active members have a 7-day program |
| Integrity | 0 orphaned rows across all 120 foreign keys + 8 soft-reference checks; 0 orphaned files |
| Gym ratings (2,961) | Main 65.8% / 17.1% / 17.1% (avg 3.79) · Annex 59.0% / 20.5% / 20.5% (avg 3.63) · overall 62.9% positive / 18.6% neutral / 18.5% negative |
| Trainer ratings (1,830) | overall 62.0% / 20.3% / 17.7%; per trainer from Mike Tolentino 73% positive (avg 3.91) down to Jerome Castillo 17% (avg 2.83) |
| Sentiment | every label comes from the app's ML engine and matches the stars; 0 duplicate texts; 52% contain Taglish; 1 flagged by the app's suspicious-feedback check |
| Logins | demo password verified (bcrypt) for all trainers + 25 random members |

Also checked in the browser (headless Edge, real login form incl. the reCAPTCHA step): Brand Ambassador (dashboard, member record with the DOCUMENTS section — both Download buttons return the PDF), Project Manager (dashboard: 696 active of 1,001, today's check-ins/sessions/revenue), a seeded member (dashboard with plan, sessions, workout) and a trainer (dashboard, 80 members). No JavaScript errors on any of them.

Re-running the seeder was tested: run 3 removed the previous run's rows and 8,411 files and rebuilt identical data from the same seed.

## What the seeder creates

- **10 trainers** (6 Main, 4 Annex) with specialties from the app's list, certifications, bios, hire dates, rates and weekly hours (`trainer_availability`). Codes `TRN-MAIN-001…006`, `TRN-ANNEX-001…004`.
- **1,000 members**, each built like an online sign-up followed by BA approval: `users` + `members` rows (`MEM-<year>-<id>` code, RFID issued on approval, approved by the branch BA), PARQ health declaration (`member_health_declarations`, ~12% with a "Yes"), Terms & Conditions acceptance, guardian consent for the few who signed up at 16–17.
- **Registration documents**: `storage/member_docs/<member_id>/registration.pdf` and `final.pdf`, rendered with the app's own template code (`jcMemberPdfData()` + `jcRenderMemberPdf()`, `includes/registration_pdf.php`). The record page lists them as "Registration form (submitted)" and "Membership agreement (approved)" with Download buttons.
- **Payments**: one completed payment per membership period, amount = plan price. Sign-up payments are GCash/Bank Transfer (as online sign-up allows) with a receipt PDF in `storage/proofs/`; renewals are online GCash/Bank Transfer verified by the BA, or Credit/Debit Card processed at the desk (PM "Process payment"). No cash.
- **Activity**: RFID entry/exit attendance only inside paid periods; Premium members get a trainer (by goal/specialty, uneven load) and trainer-booked sessions (completed / no-show / cancelled, upcoming only for active members); workout programs for active members via `autoGenerateWorkoutForMember()` → `buildWorkoutProgramFromTemplate()`.
- **Ratings**: weekly gym check-ins (`gym_sentiment`, per branch) and trainer session ratings (`session_ratings`) with category scores, review text and the app's sentiment + emotion fields, then the app's suspicious-feedback check.
- Notifications the app would have written (approvals, BA sign-up notices, trainer assignments, payment verifications, session bookings, rate-your-session prompts), already Read/Sent except the last few days of in-app items.
- Finally the app's own jobs: `auto_expire_memberships()` (lapsed → Expired/Overdue), `recalcAllTrainerRatings()`, and the monthly feedback summaries (`fiGenerateSummariesForActivePeriods()` + the 10 months before).

Every seeded row has `is_demo = 1` (column added to the 24 tables the seeder writes).

## Assumptions

1. **"Dark Aphxel" = member 22** (MEM-2026-0022, Mchlin De Leon), email `dark.aphxel@gmail.com` at seeding time and `jmgdeleon@kld.edu.ph` since 2026-10-09. `daphxel@gmail.com` (Neille Villanueva, member 23) was a different account and was deleted with the other members (it is in the backup). Since 2026-10-09 that address is the Annex BA's login.
2. **Documents are files, not rows.** The app has no document table: the record page lists `storage/member_docs/<id>/*.pdf`, the label/status comes from the file name (`registration` → submitted, `final` → approved) and the timestamp is the file's modified time. The seeder writes both files per member and sets their times: form = sign-up time (gym hours), agreement = approval time, 5 minutes to ~4 hours later the same day.
3. **PDFs show the sign-up day.** The member row holds the latest plan/trainer, so the seeder renders with the first payment's plan, price and method, the coach assigned at approval (Basic → "TBA") and the approving BA, exactly what the real flow printed on that day.
4. **Dark Aphxel's data is kept, with two unavoidable changes:** (a) all old trainers were deleted, so its sessions, trainer ratings, conversation, program and primary trainer were re-pointed to the new trainer with the same first name or the same branch (Mike Rodriguez → Mike Tolentino, etc.) instead of being deleted; (b) its 6 old **Cash** payments (ids 23, 453, 520, 521, 522, 523) were changed to **Debit Card** so the "no cash payments" rule holds. Everything else (counts, amounts, dates) is unchanged, see the verification table. It had no registration PDFs and no PARQ/T&C rows before (it predates the current sign-up flow), and still has none.
5. **Published homepage testimonials** were kept. They pointed at old trainers/ratings, so they now point at the new trainer with the same first name (Mark, Mike, Paul, Alex, Rachel, David — chosen for that reason) and at a seeded 4–5★ positive rating; gym quotes point at a 5★ check-in from the branch they mention.
6. **Removed as old data/logs** (all in the backup): `audit_logs`, `login_attempts`, `email_queue`, `trusted_devices`, `payment_audit_logs`, reset/2FA tokens, PHP session files (`C:\xampp\tmp\sess_*`, everyone is logged out), `storage/mail_worker.log`, the old `members_primary_trainer_backfill_backup` table rows, staff bell notifications about removed members, old feedback summaries, the 3 cancelled venue test bookings and their ₱5,000 rental payment, `storage/debug/*.pdf`, and orphaned profile photos / chat attachments / proofs. Announcements, CMS, page builder, plans, settings, templates, exercises and branches were not touched.
7. **Membership plans / prices**: today's plan prices are used for all history (the check is amount = plan price). Each payment buys exactly one plan period (`term_months` left NULL). The special offer (Summer Special, `is_promo`) is used only as a sign-up plan for members who joined since the plan was created (2026-08-01) and never for renewals, matching the app's "new sign-ups only" rule.
8. **Inactive = the app's own logic.** Members are written Active with their real end date, then the app's `auto_expire_memberships()` procedure flips everyone whose last period has ended to `Expired` / `Overdue` (what the daily cron does). A period is `[payment date, payment date + plan months]`; a renewal on the day the old period ends continues it, a later one starts a new period (the app's lapse rule).
9. **Terms version**: every seeded member accepted the current T&C version (v2, 12 items) — the sign-up form can't be completed without a version that has items, and page 3 of the PDF ticks those 12 items.
10. **Gender**: online sign-up doesn't ask for it, but `members.gender` exists and the record page shows it, so it is filled.
11. **Goals** are limited to the five a workout program can be built for (weight loss, muscle gain, strength, endurance, toning); the other enum values make `buildWorkoutProgramFromTemplate()` store an empty program type. Splits follow the member's days per week (2–3 Full Body, 4 Upper/Lower, 5 PPL, 6 Bro Split).
12. **Sentiment**: the app computes it with its local ML model (`ml/sentiment_service.py` via `includes/sentiment_functions.php`). Review text is assembled from topic phrase banks (equipment, cleanliness, crowding, aircon, staff, lockers, pricing, trainer knowledge, punctuality, friendliness, motivation, results, safety…) in English and Taglish; each candidate text is scored by that model and only text whose label matches the stars is used (4–5 → Positive, 3 → Neutral, 1–2 → Negative), so the stored label, score and emotion are the engine's real output. If the service is down, the seeder stores the intended label and leaves `sentiment_run_at` NULL for the app's batch job.
13. **Trainer ratings** only exist for Premium members' completed sessions with their own trainer (the app only lets Premium members rate). Gym check-ins are dated Wednesday–Sunday (the weekly check-in opens on Wednesday) inside a paid period.
14. **Payment proofs**: GCash/Bank Transfer payments need a proof in the app, and the GD image extension isn't enabled in this PHP, so each proof is a small receipt PDF (an allowed proof type) in `storage/proofs/<32 hex>.pdf`. Card payments have no proof (optional for cards), and an approval code as the reference.
15. **Not seeded**: members' self-logged workouts (`exercise_logs`), chat messages, venue bookings, Pending payments. Completed trainer sessions count as workouts on the member pages.
16. **Reproducibility**: all seeder randomness comes from fixed-seed streams. Two things come from the app and are not seeded: the exercise picks inside `buildWorkoutProgramFromTemplate()` (MySQL `RAND()`) and password salts (bcrypt). Dates are relative to the day the seeder runs.
17. **Emails**: the seeder never calls `queueEmail()`/`sendEmail()` (registration, approval and renewal emails are skipped without changing the app), and every seeded Email/SMS notification row is already `Read`/`Sent`, so the notification cron has nothing to send. All seeded addresses use the undeliverable `.test` domain.
