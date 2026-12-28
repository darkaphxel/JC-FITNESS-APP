# Data Import — bringing the gym's old records into JC Fitness

Brand Ambassadors can move a branch's existing records (Excel or CSV) into the system from
**Settings › Data Import**, and review or undo every import in **Settings › Import History**.

Built and tested on 2026-10-09.

---

## 1. How to import your records (for branch staff)

### Before you start
- You need a **Brand Ambassador** account. You can only import records for **your own branch**.
- Import in this order. Each step needs the one before it:
  1. **Members**
  2. **Payments**, which decide each member's membership dates and status
  3. **Attendance** (check-ins)
  4. **Trainer assignments**
- Nothing is emailed or texted to anyone during an import.

### Step 1: Choose what you are importing
1. In the sidebar, open **Settings**, then the **Data Import** tab.
2. Click the card for what you are importing, for example **Members**.
3. Download the template with **Excel (.xlsx)** or **CSV**.
   - The template has the right columns, one example row, and an *Instructions* sheet that explains every column.
   - You can also use your own spreadsheet. You match its columns in step 3.
4. Click **Next**.

### Step 2: Upload the file
- Drag the file onto the box, or click **Choose a file**.
- Files can be `.xlsx` or `.csv`, up to **5 MB** and **5,000 rows**.
  For a bigger list, split it into several files.
- In an Excel workbook, the **first sheet** is read. An *Instructions* sheet is skipped.
- The **first row** must hold the column names.
- Before uploading, delete the template's example row and any totals or notes rows.

### Step 3: Match your columns
- Each column in your file is matched to a field automatically. For example, "Contact No." becomes
  *Mobile number* and "Date Joined" becomes *Join date*.
- Check each match and change any that are wrong.
- Choose **Don't import** for columns you don't need.
- The **Required** chips at the top turn green once every required field has a column.
- One column with full names ("Juan Dela Cruz" or "Dela Cruz, Juan") can be split into first and last
  name. Choose **Full name (split into first + last)** for that column.
- **Members only:** choose what happens to people already in the system:
  - **Skip them**
  - **Update their details**. This only fills in what your file has. It never blanks a field and
    never changes plans, statuses or payments.
- Click **Check rows**.

### Step 4: Review (nothing is saved yet)
- Every row is marked **Valid**, **Warning** or **Error**, and the **Notes** column says why.
  - **Valid** rows will be imported.
  - **Warning** rows will also be imported. Read the note first, for example "amount differs from
    today's price".
  - **Error** rows will be **skipped**.
- Click a counter (Valid, Warnings, Errors) or use the filter to see those rows.
- To fix errors:
  1. Click **Error rows (.xlsx)** or **.csv**. The file you get has your own columns plus an
     *Import problems* column.
  2. Fix those rows.
  3. Upload that file again later.
- When you're ready, click **Import N rows** and confirm.

### Step 5: Import
- A progress bar shows how far the import is. Keep the page open until it finishes.
- If the connection drops, click **Resume**. Rows already imported are never imported twice.
- If anything goes wrong in the database, the **whole file is rolled back**. Nothing from it is kept,
  and the message names the row where it stopped.

### After importing members: print the login slips
Every imported member gets an online account with a **temporary password**, for example `JC-KMRT-4821`.
1. On the result screen, click **Print login slips** (or download them as `.csv`).
2. Hand each member their own slip.

The slips are kept **only until you sign out**. If a member loses their slip, see
"A member lost their login slip" below.

Members without an email address in your file get a sign-in address like
`mem-2025-1110@no-email.jcfitness.invalid`. It is printed on their slip. Nothing is ever sent to it.

### What the member sees the first time they sign in
They are taken to **Finish setting up your account** and can't use anything else until they finish:
1. **Password:** they replace the temporary password with their own, using the same rules as sign-up.
2. **Your details:** they fill in anything the agreement needs that your file didn't have:
   - address, birthdate and emergency contact
   - an email address, if they had none (optional)
   - a parent or guardian, for ages 14–17
3. **Health:** they answer the health questions (PAR-Q), unless your file already had all 7 answers.
4. **Agreement:** they tick the Terms & Conditions, the Risk & Release and the privacy consent, and
   type their name to sign.

Signing creates their **Registration form** and **Membership agreement** PDFs, the same documents
online sign-up and approval create. Until they finish, their member record shows a yellow
**Migrated** badge. You'll see it in **Members** and in the member's details.

### Import History and Undo
**Settings › Import History** lists every import of your branch: type, file, result, who ran it and when.
- Click the **eye** icon to see the details: every row, what happened to it and why, the members still
  waiting for their first sign-in, and the skipped rows to download.
- **Undo batch** removes everything that import added and puts back what it updated.

Undo is refused, with the reason shown, when:
- **later imports** use that import's members. Undo those first, newest first: assignments,
  attendance, payments, then members.
- members from it have **already signed in**, **finished their registration**, or have **payments,
  check-ins or sessions made in the app** since then.

### A member lost their login slip
1. Open **Import History**, then the **eye** on their members import.
2. Under **Waiting for first sign-in**, click **New temporary password** next to the member.
3. The new password is shown once. Their old temporary password stops working.

A member with a real email can also use **Forgot password** on the sign-in page.

---

## 2. Template columns

Column names don't have to match exactly; you match them on the upload screen.

**Date formats.** Any of these work:
- MM/DD/YYYY
- YYYY-MM-DD
- "Jan 15, 2024", "15 Jan 2024", "Sept 3, 2025"
- Excel date cells
- YYYYMMDD

A date like 13/04/2025 can only be day-first, so it is read that way and shown as a warning.
Two-digit years work: 95 means 1995 and 24 means 2024.

**Mobile numbers** are saved as `09XXXXXXXXX`. These forms are accepted:
- `0917…`
- `9171234567` (Excel drops the leading 0)
- `+63 917 …`
- `63917…`
- dashes and spaces

### 2.1 Members

| Column | Required | Accepted |
|---|---|---|
| Member code | optional | The code from your old system. It is kept as the member's **old code**, and the app also gives them an app code `MEM-<year joined>-NNNN`. |
| First name, Last name | required (or Full name) | Up to 50 characters each. ALL CAPS or all-lowercase names are tidied to Title Case. |
| Full name | instead of first + last | "Juan Dela Cruz", "Dela Cruz, Juan". Surname particles (de, dela, del, delos, san, sta…) and suffixes (Jr., III) are kept with the last name. |
| Email | optional | Their sign-in email. If blank, they get a no-email sign-in address. |
| Mobile number | optional | See above. |
| Birthdate | optional | A date. Must be 14 or older, as at sign-up. |
| Gender | optional | Male, Female, Other, Prefer not to say (M / F accepted). |
| Address | optional | Up to 255 characters. |
| Branch | optional | Blank = your branch. Your branch's name, short name ("Main") or code. |
| Join date | **required** | When they first joined. Not in the future. |
| Plan | optional | A plan name. A small typo is corrected, for example "Basic Montly" → Basic Monthly. If blank, it is taken from their latest imported payment. |
| RFID card no. | optional | Their existing access card. If blank, a new card number is issued, as when a member is approved. |
| Emergency contact name / number / relationship | optional | Relationship: Parent, Spouse, Sibling, Child, Friend, Other. Mother/father becomes Parent, wife/husband becomes Spouse, ate/kuya becomes Sibling, and anything else becomes Other. |
| Health conditions | optional | Free text for the trainers. |
| Health Q1 … Health Q7 | optional | The 7 PAR-Q answers: Yes/No, Y/N, Oo/Hindi, 1/0. All 7 are saved, or none. |
| How did you find us? | optional | Facebook, TikTok, Instagram, Google/Search, Friend/Referral, Walk-in, Other. Anything else is saved as Other with their words. |
| Notes | optional | Staff notes. |

A **Status** column is never imported. A member's status comes from their payments.

### 2.2 Payments

| Column | Required | Accepted |
|---|---|---|
| Member code / Member email / Member mobile | at least one | See the matching rule in section 3. |
| Member name | optional | Only to double-check the match. A different name shows a warning. |
| Payment date | **required** | Not in the future. |
| Amount | **required** | `1200`, `1,200.00`, `₱1,200`, `PHP 1200`. Old prices are fine (warning only). |
| Plan | required unless the member has a plan on file | A plan name. |
| Period start / Period end | optional | The membership period the payment covered, as recorded. If both are blank, the app's renewal rule works the period out. |
| Payment method | **required** | Cash, GCash, Bank Transfer, Credit Card, Debit Card. Also accepted: `g-cash`; `bank`, `BDO`, `BPI`, `InstaPay` (Bank Transfer); `visa` (Credit Card); `debit` (Debit Card). `card` becomes Credit Card with a warning. |
| Reference no. | optional | GCash or bank reference. |
| Receipt no. | optional | Must be unique. If blank, a receipt number is generated (`RCT-<year>-NNNNN`). |
| Payment status | optional | Blank, Paid or Completed means Completed. Refunded is kept but doesn't count toward the membership. Pending and Failed are refused. |
| Notes | optional | |

### 2.3 Attendance

| Column | Required | Accepted |
|---|---|---|
| Member code / email / mobile, Member name | one key | As for payments. |
| Date | **required** | A date. A date with the time in it ("10/01/2026 6:00 AM") also works, and then *Time in* can be left out. |
| Time in | required unless the date has the time | `6:30 AM`, `06:30`, `18:30`, `0630`, Excel times. |
| Time out | optional | Must be later than the time in. If blank, only the check-in is saved. |
| Branch | optional | Blank = your branch. Only your branch's check-ins. |

### 2.4 Trainer assignments

| Column | Required | Accepted |
|---|---|---|
| Member code / email / mobile, Member name | one key | As for payments. |
| Trainer | **required** | An active trainer of your branch. Any of these work: the name ("Coach Mark Bautista" is fine), the trainer code (`TRN-MAIN-003`), the email, or a first name only if it is unique in the branch. |
| Assigned date | optional | Blank = today. |
| Notes | optional | Saved as the assignment note. |

---

## 3. How rows are matched, and what counts as a duplicate

**Finding the member** (payments, attendance, trainer assignments):
1. **Member code.** This can be the app's `MEM-YYYY-NNNN` code or the old code imported with the member.
2. Else **email**.
3. Else **mobile number**.
   - If a mobile number belongs to more than one member, the member name in the file is used to choose.
   - If that still doesn't decide it, the row is refused: add the member code.

Other rules:
- If the code isn't found but the email or mobile is, the row is matched with a warning.
- A member of another branch is refused.
- A member who isn't in the system is refused: "import the member first".

**"Already in the system"** (members file):
- a match on the member code (app or old), **or**
- the same email, **or**
- the same mobile number **and** last name.

Such a row is a **warning**, then skipped or updated as you chose. A member of another branch is an error.

**Duplicate rows inside the file** are errors; the first one wins.

| File | Rows count as duplicates when they have the same… |
|---|---|
| Members | email, member code, mobile + last name, or name + birthdate |
| Payments | member + date + amount (+ reference no.), or receipt no. |
| Attendance | member + date + time in |
| Trainer assignments | member (a member has one trainer) |

**Already recorded in the system** (errors):

| File | Already recorded when… |
|---|---|
| Payments | the member already has a payment with the same date and amount, the receipt no. exists, or the same method + reference no. exists |
| Attendance | a check-in at the same minute already exists |

---

## 4. Valid, Warning or Error

| Result | Examples |
|---|---|
| **Error** (row skipped) | missing required field; date that isn't a date (02/30/2025) or is in the future; unknown or ambiguous plan, branch or trainer; another branch; payment for a member who doesn't exist; duplicate in the file; already recorded; invalid email; name with numbers or symbols (also stops spreadsheet formulas like `=HYPERLINK(...)`); under 14; Basic-plan member given a trainer; unsupported payment method or status; the template's example row |
| **Warning** (row imported) | member already in the system (skip/update); amount differs from today's plan price (old prices are allowed); missing optional field (email, mobile, plan); plan, branch or trainer typo corrected; day-first date; mobile that isn't a PH mobile (not saved); incomplete health answers (asked on first login); payment for a member who registered in the app (saved as history only); refunded payment; expired member given a trainer (saved as *Needs Reassignment*) |

---

## 5. What an import writes (technical)

**New tables**
- `import_batches`: one row per import. Holds the type, file name and size, branch, who ran it, status
  (`running` / `completed` / `failed` / `undone`), row and outcome counts, the column mapping, and the
  times it was started, last active, finished and undone.
- `import_batch_rows`: one row per file row. Holds the outcome, the record it touched, a message, the
  old values (so Undo can restore them), and the original cells of skipped rows.

**New columns**

| Table | Columns |
|---|---|
| `members` | `is_migrated`, `migration_completed_at`, `import_batch_id`, `legacy_member_code` |
| `payments` | `import_batch_id`, `period_start`, `period_end` |
| `attendance_logs` | `import_batch_id` |
| `trainer_assignment_log` | `import_batch_id` |
| `users` | `must_change_password` |

**Migration.** `migrations/2026_10_data_import.sql` is idempotent and **must run on every DB copy**.
The Settings page also applies it automatically the first time it opens.

**Members** are saved exactly as BA Add Member saves them:
- `users` and `members` rows
- app member code
- names stored through `sanitize()`
- `PASSWORD_DEFAULT` hash
- `is_demo = 0`
- `registered_from = 'walk-in'`

They are saved as **admitted** members:
- `approved_by` = the BA, and `approved_at` = the join date
- an RFID card
- `created_at` = the join date

Until payments are imported, they have no paid period, so their status is **Inactive**.

**Membership status** never comes from a typed column. It is recomputed from the member's completed
membership payments by `jcImportRecomputeMembership()` (includes/data_import_run.php):
- **A payment with a recorded period** covers exactly that period.
  - It continues the current run if it starts by the day after the current end.
  - Otherwise it starts a new run.
- **A payment without a period** uses the app's renewal rule, `membershipExtendedEnd()`.
  - It extends from the later of the current end date or the payment date, by the plan's months.
  - It starts a new run if the membership had lapsed. This is the same rule as
    `extendMembershipFromPayment()`.
- **The expiry rule** of `auto_expire_memberships()` then sets the status:

  | Last day of the period | Status | Payment status |
  |---|---|---|
  | today or later | Active | Paid |
  | earlier | Expired | Overdue (an *Assigned* trainer becomes *Needs Reassignment*) |
  | no paid period | Inactive | |

- The grace period and lock screen are applied by the app at runtime (`member/membership_gate.php`).
- The member's plan becomes the plan of their latest payment.
- Only migrated members are recomputed. Members who registered in the app keep their dates, and
  their imported payments are history only.

**Payments** are saved as follows:
- `Completed` (or `Refunded`)
- **the method as recorded, including Cash**. New payments in the app stay cashless.
- `processed_by`, `created_by` and `verified_by` = the BA
- `verified_at` and `created_at` = the payment date
- `term_months` filled in when the period's length differs from the plan's

**Attendance** is saved like door check-ins: one `Entry` row and one `Exit` row, `Granted`, with the
member's RFID card.

**Trainer assignments** are saved like *Manual Assign*: the `members` trainer fields plus a
`trainer_assignment_log` row.

**Silent imports.** Imports send no emails and create no notifications:
- `queueEmail()` and `sendEmail()` also refuse any `@no-email.jcfitness.invalid` address.
- The trainer-assignment database trigger's in-app notification is removed in the same transaction.

**Transactions.** Rows are written in chunks: 40 members, 250 payments, 400 check-ins or 150
assignments per request. Each chunk is one transaction together with its `import_batch_rows`, so
progress is exactly what was committed. A database error rolls back the chunk, then removes the
earlier chunks too (`jcImportFail`), and the batch becomes *Failed*.

**Activity log** (`audit_logs`). The PM's Audit Trail shows these entries under System › Data imports:

| Action | Shown as |
|---|---|
| `DATA_IMPORT` | Data Imported |
| `DATA_IMPORT_UNDO` | Import Undone |
| `DATA_IMPORT_FAILED` | Import Failed |
| `DATA_IMPORT_LOGIN_RESET` | Imported Member Login Reset |
| `MIGRATION_COMPLETED` | Imported Member Registered |

**Security**

| Area | What's in place |
|---|---|
| Access | BA only, on the page and on every API call. 401 when signed out; 403 for PM, trainers and members. |
| CSRF | Required on every POST. |
| Database | Prepared statements everywhere. |
| Uploads | File type checked by extension and content (`.xlsx` must be a real ZIP workbook; CSV must be text). Size and row limits apply. |
| Upload storage | Outside the public web root, in `<web root's parent>/jc_private/imports` (`C:\xampp\jc_private\imports` here; set `JC_IMPORT_DIR` to change it), with `storage/imports` (web access denied) as a fallback. |
| Upload clean-up | The original file is deleted as soon as it is read. The parsed rows are deleted when the import finishes, fails or is cancelled. Abandoned uploads are deleted after an hour (or after a day at most). |
| Exported files | Error-row files guard against formula injection: cells starting with `=`, `+`, `-`, `@`, tab or CR get a leading `'`, which is removed again when that file is uploaded. |

**Files**

New files:

| File | What it is |
|---|---|
| `brand_ambassador/settings.php` | The page: tabs, wizard and history |
| `brand_ambassador/data_import_api.php` | The JSON API and downloads |
| `includes/data_import.php` | Reading, fields, normalizers, validation, templates and error files |
| `includes/data_import_run.php` | Writing, status recompute, rollback and undo |
| `includes/migrated_member.php` | The first-login gate |
| `member/complete_registration.php` | The member's first-login steps |
| `migrations/2026_10_data_import.sql` | The schema migration |
| `tests/import_samples/` | Sample files and their generator |

Changed files (small edits):

| File | Change |
|---|---|
| `includes/auth.php` | The gate is called from `enforceAccountActive()` |
| `includes/ui_sidebar.php` | BA *System › Settings* item |
| `includes/ui_modals/member_view.php` | *Migrated* badge and document note |
| `brand_ambassador/members.php` | Badge in the list |
| `includes/mail_queue.php`, `includes/mailer.php` | No-email address guard |
| `includes/password_policy.php` | A chosen password clears the temporary-password flag, including through Forgot password |
| `member/session_guard.php` | Leaves the page when bounced to the setup page |
| `project_manager/audit_trail.php` | Labels and filter |
| `assets/css/jc-ui.css` | `di-*` block |
| `composer.json`, `composer.lock`, `vendor/` | `shuchkin/simplexlsx` |

---

## 6. Assumptions and decisions

1. **The BA had no Settings page.** Only the Project Manager had one (`project_manager/settings.php`,
   PM-only).
   - I created a BA Settings page with the two tabs, built like the PM's Settings: tab bar, cards and
     tables.
   - So it can be reached, the BA sidebar has one **System › Settings** item, in the same place as the
     PM's.
   - There is no separate "Data Import" sidebar item.
2. **I used SimpleXLSX instead of PhpSpreadsheet.**
   - PhpSpreadsheet needs PHP's `zip` and `gd` extensions. Both are switched off in this XAMPP's
     `php.ini`, and every server you deploy to would need them too.
   - I installed `shuchkin/simplexlsx` with Composer instead. It is a pure-PHP `.xlsx` reader from
     the author of `simplexlsxgen`, which the project already uses, and needs no extensions.
   - Templates and error files are written with the project's own `JcXlsx` writer.
   - Composer itself was run once with `-d extension=zip` so it could unpack the download. `php.ini`
     was not changed.
   - The reader sits behind one function (`jcImportReadFile`), so PhpSpreadsheet could replace it later.
3. **Branch-locked, like every BA page.** A BA imports only their own branch. A blank branch cell means
   their branch, and another branch is an error.
4. **Join date is required** for a new member. It becomes the member's `created_at` and `approved_at`,
   and the year in their app code. Members in the existing-members file may leave it blank.
5. **Old codes are kept, and members get app codes too.** The old system's code is stored as
   `legacy_member_code`, so later files can use either code. The app code `MEM-<year joined>-<id>`
   keeps the app's format.
6. **Imported members are admitted members**, with an RFID card and `approved_by/at`.
   - The app treats "has an RFID" as "admitted before" (for example, in Reactivate), so they never
     land on Approve Members.
   - Without payments their status is *Inactive*, which locks the portal until they pay online — the
     same as any lapsed member.
7. **Temporary passwords.** The app had no "must change password" flag, so I added
   `users.must_change_password`.
   - Each member gets a random, readable temporary password, stored only as a bcrypt hash.
   - The plain password lives only in the BA's session, for the printable login slips, and disappears
     at sign-out.
   - The BA can issue a new one from Import History.
   - Setting any password (first login, Forgot password, or profile) clears the flag.
8. **Members without an email** get `mem-YYYY-NNNN@no-email.jcfitness.invalid`.
   - The domain is reserved and never delivers.
   - The mailer refuses that domain, so cron reminders can't bounce.
   - The member can add a real email on first login.
9. **First login also asks for missing contract details** (address, birthdate, emergency contact, and
   a guardian for 14–17), because the agreement PDF prints them. Sign-up requires them too.
10. **Health answers.** All 7 answers in the file are saved with the paper form's wording version
    (`Jc.pdf-p2-2026-09`), dated the join date. Partial answers are not saved and are asked on first
    login.
11. **The agreement creates both documents at once** — the registration form and the final membership
    agreement — because an imported member is already admitted. The staff name on the agreement is
    the BA who imported them. No emails.
12. **Status rule.** I read "computed from the payment periods" as described in section 5: recorded
    periods are used as they are; the app's renewal rule fills gaps; the app's expiry rule decides
    Active or Expired.
13. **Payments for members who registered in the app** are saved as history but don't change their
    dates. Recomputing an app member's dates could undo staff decisions.
14. **Imports are silent.** No emails, and no in-app notifications. Hundreds of "new member assigned"
    notifications to trainers for historical assignments would be noise. Undoing an assignment
    restores the previous trainer silently too.
15. **Trainer assignments follow the app's rules:**
    - only Premium members can have a trainer
    - only active trainers of the branch
    - an expired member's assignment is saved as *Needs Reassignment*
    - replacing a trainer cancels the member's upcoming sessions with the old trainer, as in the app
    - trainer capacity limits are **not** enforced, because these are historical assignments
16. **What counts as a duplicate payment:** same member, date and amount; or a known receipt; or the
    same method + reference.
    - Two genuine payments with the same amount on the same day would need different dates or a
      reference number.
17. **Pending or failed payments are refused.** Only payments that happened are imported.
18. **Undo blockers go beyond "later batches".** Undoing a members import is also refused once its
    members have signed in, finished registration, or have payments, check-ins or sessions made in
    the app. Otherwise Undo would delete real activity.
19. **Interrupted imports.** If the browser closes mid-import, the batch shows as *Interrupted* after
    15 minutes idle. It can be undone, or resumed from the same page if it is still open.
20. **Limits:** 5 MB and 5,000 rows per file, so a request never runs long. Members are hashed in chunks
    of 40.
21. **Names with digits or symbols** (`=`, `+`, `@`, `<`, brackets and so on) are refused. This catches
    "TOTAL" rows and keeps spreadsheet formulas out of the database.

---

## 7. Test results (2026-10-09, local XAMPP, BA Maria Santos, Main branch)

Sample files are in `tests/import_samples/`, with fake people only (`@example.com`, 0917-555/0917-111 numbers):

| Type | Clean file | Messy file | Other |
|---|---|---|---|
| Members | `members_clean.csv`, `members_clean.xlsx` | `members_messy.csv` | `members_existing.csv` (existing members, for Skip/Update) |
| Payments | `payments_clean.csv` | `payments_messy.csv` | |
| Attendance | `attendance_clean.csv` | `attendance_messy.csv` | |
| Trainer assignments | `assignments_clean.csv` | `assignments_messy.csv` | |

Regenerate them with `php tests/import_samples/make_samples.php`.

All the UI runs below were driven through the real Settings page in headless Edge, logged in as a BA:
choose → upload → match → review → confirm.

| Test | Result |
|---|---|
| Members, clean CSV | 12 rows → 11 valid + 1 warning (no email) → **12 added**. Each member got an app code, old code, RFID, bcrypt hash, temporary-password flag, PAR-Q row, `is_demo = 0` and status Inactive. The no-email member got `mem-2025-1110@no-email.jcfitness.invalid`. |
| Members, Excel (.xlsx) | Real date cells and numeric phone cells (leading 0 lost) were read correctly, and the Instructions sheet was skipped. After the CSV import, all 12 were recognised as **already in the system** by mobile + last name. |
| Members, messy CSV | 15 rows → **1 valid, 5 warnings, 9 errors**, matching the expected outcome. Warnings: typo plans corrected; day-first date; "Tita" saved as Other; incomplete PAR-Q; landline not saved. Errors: missing and impossible join dates, bad email, duplicate email, one-word name, unknown plan, Annex branch, under 14, "TOTAL" row. The status column was ignored, and a blank row was skipped. |
| Members, existing (Update) | 1 added, **2 updated** (only the given fields; old values stored), 1 no change, 1 refused (Annex member). In Skip mode the same file gives 1 new, 3 skipped, 1 error. |
| Payments, clean | 14 added; cash kept as recorded. **Statuses all as expected** (today = 2026-10-09): 8 Active (for example Andrea Aug 3 → Nov 3, three periods merged), 3 Expired/Overdue (including Francis, ended Oct 5, so in the app's grace period), 1 Inactive (Leo, no payments). Dennis's payment had no period, so the app rule gave Aug 10 + 3 months = Nov 10. Jerome was found by mobile number. |
| Payments, messy | 13 rows → 2 valid, 3 warnings, 8 errors. Warnings: old price, `card` → Credit Card, refunded. Errors: unknown code, already recorded (with its receipt no.), future date, missing amount, Cheque, no member key, duplicate in the file, Pending. Re-uploading the clean file after importing it gives 14/14 "already recorded". |
| Attendance | Clean: 25 visits → 25 Entry + 24 Exit logs (one had no time out), with RFID. Messy: a combined "Check-in" date-time column was matched to *Date* → 2 valid, 4 errors (duplicate, time out before time in, unknown code, "yesterday"). |
| Trainer assignments | Clean: 5 assigned, by name, trainer code, email and "Coach …". The expired member got *Needs Reassignment*. Messy: 1 valid, 4 errors (Basic-plan member, unknown trainer, Annex trainer, member twice). |
| No emails, no notifications | `email_queue` stayed at **0** and `notifications` at **7,777** through every import, undo and first login. |
| Access control | PM, trainer and member got **403** on `settings.php` (both tabs) and on every API call (GET and POST). Signed-out users get 302 to login (page) or 401 (API). A BA POST without a valid CSRF token gets 403. The PM settings page and the PM and trainer shells show nothing import-related. |
| Migrated member's first login | The temporary password from Import History signed in through `Auth::login()` (what `login.php` calls) and went to `/member/dashboard.php`, which redirected to the setup page. Member pages returned 403 while setup was pending. A weak password and a wrong signature were refused. The member answered the missing birthdate and the PAR-Q, and signed. Result: `registration.pdf` + `final.pdf` generated (3 pages, rendered and checked), T&C acceptance saved, flag cleared, *Migrated* badge gone, dashboard reached. Normal members are not affected. |
| Undo | The members batch was refused while later batches used it ("Undo them first: #2 Payments, #3 Attendance, #4 Trainer assignments, #5 Members"). The update batch was refused while its member had signed in and registered. Assignments, attendance, payments, update batch and members were then undone. **Every table returned to its exact baseline count.** Katrina's original address and emergency contact were restored, the member's PDF folder was removed, and statuses were recomputed (Inactive) after the payments were undone. |
| Failure rollback | 60-member file in 2 chunks. Chunk 1 committed 40 rows; chunk 2 hit a forced database error. Result: all 40 removed automatically, counts identical, batch *Failed*, message names row 47, Undo not offered. |
| API path + login slips | A curl-only import went through upload → validate → start → chunk → finish. Slips CSV and the print view list each member's sign-in email and temporary password. Another session can't download them. Undo via the API worked. |
| Templates | All 8 downloaded. The 4 `.xlsx` open in Excel with no repair, with a Data sheet and an Instructions sheet. Uploading a template unchanged flags its example row; CSV guide rows (`#`) are ignored. |
| Error-row file and formula guard | `=HYPERLINK(…)`, `+63…` and `@SUM` came back as `'=…`, `'+…` and `'@…`, the `.xlsx` opened cleanly in Excel, and re-uploading restored the values. |
| Screens | Desktop 1536 px and phone 390 px (no sideways scroll), light and dark, no JavaScript errors. |

**Left in the database on purpose:**
- Import History keeps the 11 test batches (#1–#11), all *Undone* or *Failed*. The data they
  wrote is gone.
- `audit_logs` gained 25 entries from testing (imports, undos, the test login and password change).
  Activity logs are not deleted.

To start the defense with an empty Import History, run
`DELETE FROM import_batches WHERE batch_id <= 11;`. Their rows in `import_batch_rows` are removed
with them.

---

## 8. Not covered / follow-ups

- **Login slips** are kept only in the BA's session. If the BA signs out before printing, use
  **New temporary password** per member.
- **Other database copies** need `migrations/2026_10_data_import.sql`. The Settings page also applies it
  on first open.
- **PM Add Member** and the PM side don't use the import. Import is a BA tool, by request.
- **Trainer capacity** (hours per week) is not checked for imported assignments.
- **PhpSpreadsheet** can replace SimpleXLSX once `zip` and `gd` are enabled on every server
  (`jcImportReadFile`).
