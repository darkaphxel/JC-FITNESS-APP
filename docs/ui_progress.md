# UI sprint (PM + BA) — progress

Scope: Project Manager (`project_manager/`) and Brand Ambassador (`brand_ambassador/`) pages,
incl. `includes/report_view.php`, `includes/analytics_view.php`, BA `assign_trainer.php` /
`manual_assign.php`. Trainer, member and public pages are OUT of scope and must stay unchanged.

**Resume rule:** a new session reads this file and continues from the first unchecked item.

## Baseline (before the sprint, 2026-09-30)

Measured with the scratch script (in-scope page files: 14 PM + 14 BA + report_view + analytics_view):

| Metric | Before | After |
|---|---|---|
| `<style>` lines | 7037 | 390 (PM shell 357: Page Builder styles + legacy tokens it needs; BA shell 33) |
| inline `style=` attributes | 654 | 11 (data-driven bar widths / calendar positions, JS-toggled display, Page Builder modal) |
| distinct hex colors | 194 | 3 (Page Builder `.table-dark`, one email-HTML colour, one `&#039;` false positive) |

Per-file before: PM dashboard 1084/39/24 · dashboard_content 47/25/15 · members 497/13/23 ·
payments 100/18/23 · trainers 346/12/17 · branches 161/61/20 · admins 136/8/16 ·
audit_trail 85/54/40 · communications 1067/11/51 · settings 702/45/28 · feedback_analytics 150/25/13 ·
trainer_feedback 82/11/14 · BA dashboard 728/89/47 · members 48/40/22 · approve_members 71/43/14 ·
payments 51/19/4 · attendance 314/17/25 · trainers 75/26/24 · trainer_schedule 256/14/17 ·
upload_attendance 304/10/13 · notifications 256/22/56 · assign_trainer 36/1/4 · manual_assign 64/6/6 ·
sessions 377/38/27 · report_view 0/5/13 · analytics_view 0/2/14 (style lines / inline / hex).

## Checklist

### Phase 1 — master modal documented
- [x] PM "View Member" modal documented (below)

### Phase 2 — design system + shared components
- [x] jc-ui.css foundations (type, spacing, radius, borders, motion, focus, formats)
- [x] icon policy + map (below — no architecture doc exists in the project)
- [x] buttons (+ Bootstrap .btn-* mapping, scoped to PM/BA)
- [x] tables (.jc-table client + server mode, PHP jcTableToolbar/jcPagination)
- [x] badges (jcStatusBadge)
- [x] cards + stat tiles
- [x] charts (jcChart, values tag, jcSparkline)
- [x] modals (.jc-modal from master, move-to-body helper, jcConfirm/jcAlert/jcToast)
- [x] empty / loading / skeleton / alerts
- [x] includes/ui.php helpers
- [x] includes/ui_modals/ shared detail partials (member_view, trainer_view + schedule, payment_view)
- [x] tests/ui_kit.php (checked at 1280 + 390, light + dark: no sideways scroll, search, values tag, modal on body with blur, stacked confirm)
- [x] component API documented (below; the project has no architecture doc)

### Phase 3 — sidebars + headers
- [x] includes/ui_sidebar.php + includes/ui_header.php (menu arrays `jcMenuPM()` / `jcMenuBA()`)
- [x] PM shell switched, old sidebar CSS/JS removed
- [x] BA shell switched, old sidebar CSS/JS removed
- [x] Members sub-menu behaviour fixed (desktop + drawer + keyboard)
- [x] checks (1280/390, light/dark; trainer + member dashboards unchanged, no console errors)

**What was wrong with the PM Members sub-menu (reproduced before the fix):** after clicking "Active", three
items were highlighted at once — the Members parent (it got its own `active` class), "All members" (its
`members.php` URL matched any Members page by file name) and "Active". Filtering or paging inside Active
(`members.php?…&status=Active&page=2`) dropped the Active highlight because only an exact URL match counted,
leaving "All members" lit. Clicking the parent while on a Members page collapsed the group but left the parent
highlighted, the open state wasn't remembered, and every item shifted 4px on hover (`translateX`). Now one
rule (`jcNavActivate`) picks the single best match (same file + all of the item's query params), the child
gets the active style and the parent only brand text, the group animates open/closed (150ms grid-rows,
chevron rotates), its state is kept in sessionStorage, the current page's group is always open, children
close the phone drawer, and the parent is a `<button aria-expanded>` (Enter/Space).

### Phase 4 — feedback & sentiment
- [x] shared layout `includes/feedback_view.php` (period bar, 4 KPIs, sentiment bar, rating trend + distribution, category radars, themes chips, trainer ranking, server-paged feedback table + view modal); `source` mode ('gym' | 'trainer') for the PM pages: 5 KPIs (rating, responses, Positive / Neutral / Negative), sentiment over time, category breakdown radar, rating trend, themes
- [x] PM Feedback & Ratings sidebar group → Gym Sentiment (`gym_sentiment.php`) + Trainer Sentiment (`trainer_sentiment.php`; trainer ranking + per-trainer radar / hide-unhide modal); shared PM pieces in `includes/pm_sentiment_tools.php` (AI summary, flagged queue, batch / summaries, export). Replaced feedback_analytics.php + trainer_feedback.php (moved to `_deprecated/`); the Testimonials tab was removed
- [x] PM dashboard sentiment tiles + Needs Attention tiles (.jc-stat)
- [x] BA dashboard sentiment tiles + Needs Attention tiles (.jc-stat)
- [x] analytics_view Satisfaction (BA tab; PM Analytics has no Satisfaction tab) + Range → period pills
- [x] numbers match the pre-sprint values (BA Main Branch, Last 6 months: 2,202 responses = 1,681 trainer + 521 gym,
      avg 4.02, 201 negative — same before/after; dashboards 4.0★ / 28 latest-week / 115 responses / 72.2·16.5·11.3% (PM),
      4.2★ / 61 / 78.7·14.8·6.6% (BA) — unchanged). 390px: no sideways scroll, no JS errors; dark + re-theme OK.

### Phase 5 — PM rollout (done: every page checked at 1280 light and 390 dark — no console errors, no page-level sideways scroll)
- [x] dashboard.php (shell) + dashboard_content.php — dashboard on .jc-stat / .jc-card / jcSparkline (.jc-hero) / .jc-table / jcChart; shell: ~420 lines of dead CSS, the dead branch/admin/trainer modals and JS, the Bootstrap toast, pm-stat-tile.css, dashboard-shared.css, jc-chart-theme.js, jc-pie-percent.js and JC_CHART_PALETTE removed (85 KB → 63 KB)
- [x] members.php — server table (search/branch/status, sortable), 3 .jc-stat, master member view
- [x] payments.php — server table + filters, 4 .jc-stat, jcChart (doughnut/bar/line), process/verify/view modals on the master template; Swal → jcAlert/jcToast
- [x] trainers.php — client .jc-table (search, branch/status filters, sortable), 4 .jc-stat, shared trainer view/schedule partial (shell's old copies + tp-* CSS removed), Swal → jcConfirm/jcToast
- [x] branches.php — cards → client .jc-table, 4 .jc-stat, add/edit (one form modal) + view on the master template, delete → jcConfirm; custom overlay/backdrop code and the shell's dead branch modals/JS removed
- [x] admins.php — client .jc-table (search, branch/status filters), 4 .jc-stat, shell edit modal on the master template; injected backdrop CSS and the shell's dead Add Admin modal removed
  - 2026-10-05: merged into branches.php. Each branch's manager (role 2) is added with the branch and edited, replaced or re-invited from it; the sidebar item and the shell's #editAdminModal are gone and admins.php only includes branches.php. Branch form: Region → Province → City / municipality pickers that open one after another (assets/data/ph_locations.json, PSGC), name "JC Fitness <city> [area]" (includes/branch_helpers.php), manager email required (no generated addresses), branch phone + manager mobile = 11 digits starting with 09 (digits only, like JC_PHONE_REGEX).
- [x] audit_trail.php — both tabs server .jc-table (same queries; q/per_page via jcTableParams, ?search= still read), 5 .jc-stat, .jc-tabbar, shell audit detail modal → jcDetail (adds IP address)
- [x] communications.php — ~1,070-line <style> removed; compose form on shared fields + new .jc-choice cards / .jc-drop; 5 .jc-stat; recent announcements → client .jc-table; toasts → jcToast (errors now show as errors)
- [x] settings.php — ~700-line <style> removed; .jc-tabbar (`?tab=` deep link), plans + backups as client .jc-table, plan overlay → master-template modal, settings rows (.jc-setting + switches), Swal/alert()/confirm() → jcConfirm/jcAlert/jcToast; no more global `showNotification` override
- [x] reports (includes/report_view.php, PM + BA) — .jc-stat, .jc-card, period pills + branch select, .jc-tabbar, jcChart (doughnut/bar/hbar), tables → .jc-table; print layout rebuilt on the components
- [x] analytics (includes/analytics_view.php, PM + BA) — KPI strip → .jc-stat with deltas, period pills + branch/compare selects, .jc-tabbar, every chart → jcChart (stacked, mixed bar+line, dual-axis, doughnut), heatmap → .jc-heat, tables → .jc-table; old rp-*/an-* screen CSS deleted from reports-shared.css (380 → 94 lines)

### Phase 6 — BA rollout (done: every page checked at 1280 light and 390 dark — no console errors, no page-level sideways scroll)
- [x] dashboard.php — built-in dashboard on .jc-stat / .jc-hero + jcSparkline / client .jc-table / jcChart (same queries; numbers checked: sentiment 4.2★ · 78.7/14.8/6.6%, 30-day revenue ₱361,300 = DB); copy-pasted values-toggle plugin + jc_sparkline + renderDashCharts removed; ~400-line shell <style> → 35 lines (legacy tokens, Bootstrap dark overrides and unused .stat-card/.card/.table/.badge/.alert rules gone); dead shell JS removed (Swal add-member/add-trainer/edit-trainer/toggle-trainer/schedule copies — the pages define their own —, escapeHtml, two showAddTrainerModal copies, showAddMemberModal); pm-stat-tile.css, dashboard-shared.css, jc-pie-percent.js unlinked (105 KB → 62 KB)
- [x] members.php — SERVER-side search + status/plan/trainer filters + sort + pagination (branch lock kept on every query), 4 .jc-stat, add/assign/reactivate modals on the master template, new terminate modal (replaces the Swal select), Swal → jcConfirm/jcAlert/jcToast; shell view/edit member + view trainer → shared partials
- [x] approve_members.php — SERVER-side search + plan filter + sort + pagination (branch-locked copy of getPendingMembers' query; ?review=ID lists that member first), 2 .jc-stat, view details on jcDetail, approve/reject modals on the master template, Swal → jcAlert/jcToast; hand-rolled modal moving removed (jcAdoptModals)
- [x] payments.php — .pay-modal overlays → master-template modals (proof viewer, verify with the tick, reject), payAlert → jcToast (name kept), server .jc-table (status pills, search, sort, 10/20/50 rows), 4 .jc-stat; verify tick, payment rule and CSRF unchanged
- [x] attendance.php — server .jc-table (q + status/type, 25/50/100 rows, 50 default as before), date presets → period pills + custom range, 6 .jc-stat, print via the report print layout
- [x] trainers.php — client .jc-table (search + status), 4 .jc-stat, add/edit on the master template (spec picker → .jc-spec-*), page copies of the view/schedule modals removed (shell partials used — the page's duplicates shared their IDs), Swal → jcConfirm/jcAlert/jcToast
- [x] trainer_schedule.php — 5 .jc-stat, week calendar → new .jc-week component with prev/next/this-week links, upcoming list → client .jc-table; broken "View profile" (view_trainers.php does not exist) → shared trainer modal
- [x] upload_attendance.php — ~300-line <style> removed; drop zone → .jc-drop, new .jc-file-chip / .jc-progress, result → .jc-alert, format guide → .jc-table, tips → .jc-alert; upload handler, XHR progress and sample CSV unchanged
- [x] notifications.php (BA side only; trainer/notifications.php has its own copy of the modal and is untouched) — ~260-line <style> removed; feed → client .jc-table + view modal, inquiries → client .jc-table + view modal with Mark as replied, compose modal on the master template with the Communications components, confirm() → jcConfirm, showToast → jcToast / in-modal errors
- [x] sessions.php — ~380-line <style> removed; new shared .jc-cal (month grid + week hour grid), 4 .jc-stat, time-off requests → .jc-table, custom overlays → master-template modals (details via jcDetail, venue form), Swal → jcConfirm/jcAlert/jcToast; sessions_ajax.php unchanged
- [x] assign_trainer.php / manual_assign.php — admin.css, jc-modal.css, the page <style> blocks and the old sidebars removed; standalone .jc-staff pages (.jc-standalone) on shared components: workload/capacity tables with .jc-progress, member cards (.jc-kv), Bootstrap tabs on .jc-tabbar, client tables, reassign modal on the master template, bulk confirm() → jcConfirm; POST handlers unchanged
- [x] reports / analytics (BA) — shared views from Phase 5; checked in the BA shell at 1280 light and 390 dark (no errors, no sideways scroll)

### Phase 7 — sweep + final check (done)
- [x] native alert()/confirm() → helpers (none left in PM/BA; PM session-expired overlay → jcAlert)
- [x] hex → tokens, FA5 → FA6, UI emoji → icons (exceptions below)
- [x] unused CSS removed (checked against trainer/member/public): pm-stat-tile.css, dashboard-shared.css, admin.css, jc-chart-theme.js → backups/deprecated/; unused legacy aliases dropped from jc-ui.css; jc-modal.css unlinked from the BA shell
- [x] final checks: all 13 PM + 12 BA pages at 1280 light and 390 dark (no JS errors, no page-level sideways scroll, no FA5); trainer dashboard + My Members + Sessions and member dashboard + Payments + Attendance load with no errors and unchanged styling; CSRF-protected handlers untouched; BA members/approve lists stay branch-locked
- [x] after-totals recorded (table above)

## Phase 1 — master modal: PM "View Member"

Source: markup `project_manager/dashboard.php` (#viewMemberModal, lives in the shell, outside
#content-area); page CSS + `openViewMemberModal(m)` in `project_manager/members.php`; base styles
`assets/css/jc-modal.css`.

- **Backdrop**: Bootstrap `.modal-backdrop` appended to `<body>` (covers sidebar + header).
  `background-color: rgba(0,0,0,.5) !important; backdrop-filter: blur(6px); opacity: 1 !important;
  transition: none` (jc-modal.css). Note: admins.php injects a global override
  (rgba(0,0,0,.3) + blur 10px) and trainers.php another (rgba(0,0,0,.35) + blur 6px) that leak
  to every later page in the SPA — the master value is the jc-modal.css one.
- **Size**: `.modal-dialog.modal-dialog-centered.modal-lg`, overridden to `max-width: 580px`.
- **Shell**: `.modal-content.jc-modal` — no border, radius 12px, overflow hidden,
  shadow `0 20px 60px rgba(0,0,0,.15)`.
- **Open animation**: scale(.96)→1 + fade, 180ms `cubic-bezier(.34,1.56,.64,1)` (overshoot).
- **Header**: `.jc-modal-header--red`, 64px, padding 24px, brand gradient
  (#dc3545 → #dc3545 50% → #ff6b7a), white text, two decorative translucent circles
  (100px rgba(255,255,255,.1) top-right, 60px rgba(255,255,255,.07) bottom). Title `fa-user` +
  static "Member", 19px/700, gap ~10px. Close: 32px round `rgba(255,255,255,.15)` button,
  `fa-times`, hover .25.
- **Body**: `#fff !important`, padding 24px, max-height 72vh, own scroll, thin scrollbar.
- **Avatar / name / badge block**: centred column, margin-bottom 20px. 96px ring (3px padding,
  brand bg, soft red shadow) holding the photo or initials fallback (3px white border, brand
  gradient, 32px/700 white). Name 20px/700 #212529, mb 8px. Code pill #f3f4f6 / #6c757d,
  12px/700, 3px 12px, radius 20px. Status pill `.mbr-status` (12px/700, tinted bg + tinted
  1px border + fa-circle dot).
- **Section titles**: `.jc-section-title` — .85rem/700 uppercase, letter-spacing .5px, brand
  text, 3px brand left bar, padding-left 10px, one icon (`fa-id-card` Personal Information,
  `fa-dumbbell` Membership Details), mb 16px. Sections 24px apart.
- **Detail grid**: `.jc-form-grid` 2 columns (1 below 576px), column-gap 24px, row-gap 16px,
  padding-left 13px (aligns with the section title text).
- **Field**: label row = 11px icon (#e57373) + label 11.5px/700 uppercase #6c757d; value box
  #f9fafb, 1px #e5e7eb, radius 8px, padding 12px 14px, value 13.5px/600 #212529, single line
  with ellipsis + title tooltip; empty value = "Not assigned", #adb5bd italic.
  Assignment status = inline-coloured pill.
- **Footer**: `.jc-modal-footer` white, border-top 1px #EEEEEE, padding 16px 24px,
  right-aligned, gap 12px; one "Close" `.jc-btn--secondary` (40px, white, #D1D5DB border).
- **Dark mode**: none — body, fields and text stay light (hard-coded hex); only the backdrop is
  theme-neutral.

What the new `.jc-modal` keeps vs changes (per the sprint spec): keeps the brand header with
decorative circles, the centred avatar/name/code/badge block, one-icon section titles with the
brand bar, the 2-column boxed detail grid, the right-aligned footer and the backdrop
(rgba(0,0,0,.5) + blur 6px, whole viewport). Changes: every colour → `--jc-*` tokens (so dark
mode works), no per-field icons, label 12px muted, value 14px, animation 150ms ease scale .98→1
(no overshoot), badge → `.jc-badge`.

## Component API (Phase 2) — the project has no architecture doc, so it lives here

Files: `assets/css/jc-ui.css` (tokens + components), `assets/js/jc-ui.js` (theme + components),
`includes/ui.php` (PHP helpers), `includes/ui_modals/*.php` (shared detail modals), `tests/ui_kit.php`.
Scope switch: `<html class="jc-staff">` on PM/BA shells (and ui_kit). Trainer/member never get it.

Layout rules: `.jc-page` = page wrapper (column, 24px gaps) · `.jc-page-head` + `.jc-page-title` (20/600)
+ `.jc-page-sub` + `.jc-page-actions` · `.jc-grid-2` (2 cols, 1 below 991) · `.jc-stat-grid` (4 ≥1200, 2 ≥576,
1 below; `--3` for exactly three tiles) · 4px spacing grid · radius 12 cards/modals, 8 controls, 999 pills.

- Buttons: `.jc-btn` + `--primary|--secondary|--ghost|--danger|--icon`, `--sm|--lg`; `jcBtnLoading(btn, on)`; Bootstrap `.btn-*` mapped inside `.jc-staff`.
- Card: `.jc-card` > `.jc-card-header` (`.jc-card-title`, `.jc-card-sub`, `.jc-card-actions`) + `.jc-card-body` [`--flush`] + `.jc-card-footer`.
- Stat: PHP `jcStat([icon,label,value,variant,delta,deltaLabel,sub,onclick|href])` → `.jc-stat` (`--success|--warning|--info|--neutral`).
- Badge: PHP `jcStatusBadge($status, $label)` / JS `jcStatusBadge(s, label)` → `.jc-badge--{active,pending,expired,…}`; `jcBadgeVariant()`.
- Stars: PHP `jcStars($r)` / JS `jcStarsHtml(r)`. Chips `.jc-chip` (aria-pressed), pills `.jc-pills > .jc-pill`, tabs `.jc-tabbar > .jc-tabbar-item`.
- Table (client): `<div class="jc-card jc-table-card">` + `jcTableToolbar([...])` + `.jc-table-wrap > table.jc-table[data-jc-table][data-per-page][data-empty-title]`; filters `select[data-jc-filter="key"]` match `tr[data-key]`; `jcTableRefresh(table)` after script changes.
- Table (server): `$p = jcTableParams($sortable, $defSort, $defDir)`, `jcTableClamp($p, $total)`, `jcTableToolbar(['server'=>true,'q'=>$p['q'],'keep'=>[…]])`, `jcSortTh($label,$key,$p)`, `jcPagination($total,$p)`, `jcUrl($overrides)`; SPA navigation via `jcNavigate(url, el)` → `loadContent` inside `#content-area`.
- Row actions: `jcIconBtn($icon,$label,$attrs)`, `jcRowMenu([...items, 'divider', danger item])`; cells `.jc-cell-primary` / `.jc-avatar` / `.jc-cell-name` / `.jc-cell-sub`, `.jc-num`, `.jc-col-actions`, `[data-priority="low"]`, `.jc-truncate`, `.jc-clamp-2`.
- Empty/loading: `jcEmpty()`, `jcEmptyRow()`, `.jc-loading`, `.jc-spinner`, `.jc-skeleton`; alerts `.jc-alert--info|success|warning|danger` (legacy `.jc-info-box*` mapped).
- Charts: `jcChart(canvas|id, {type:'line'|'bar'|'hbar'|'doughnut', labels, series:[{label,data,color,compare}], format:'money'|'number'|'percent'|'rating', id, compact, centerLabel})` or a plain Chart.js config; dataset `jcColor`/`jcColors`/`jcCompare`. Auto values tag (session-remembered), HTML legend, doughnut centre total, no-data state, re-theme without animation. `jcChartLoading(canvas,on)`. Markup: `.jc-card > .jc-card-header + .jc-chart-body > .jc-chart-box[--compact] > canvas`.
- Sparkline: PHP `jcSparkline($values, ['id','labels','type'])` (gets the values tag of its card). 100% bar: `.jc-hbar > span.is-success|is-neutral|is-brand`.
- Modals: Bootstrap `.modal` + `.modal-content.jc-modal` > `.jc-modal-header` (`h2.jc-modal-title`, `.jc-modal-close` fa-xmark) + `.jc-modal-body` + `.jc-modal-footer`; sizes `.modal-sm` 400 / default 560 / `.modal-lg` 800 / `.modal-xl` 1100. jc-ui.js moves every modal to `<body>` (`jcAdoptModals`), focuses the first field, returns focus, blocks close while a submit is in flight and asks before discarding typed changes.
- Detail views: JS `jcDetail.head({photo,initials,name,code,badges})`, `.section(title, icon, html)`, `.grid([{label,value|html,full,wrap,empty}])`, `.metrics()`, `.list()`, `.loading()`, `.error()`. Partials: `jcRenderMemberView(m, extras)` / `jcShowMemberView()`, `jcRenderTrainerView(t, specs)` / `jcOpenTrainerView(t|id)` / `jcOpenTrainerSchedule(id,name)`, `jcRenderPaymentView(p)`.
- Dialogs/toasts: `jcConfirm({title,text,confirmText,cancelText,variant:'warning'|'danger'|'info',icon}) → Promise<bool>`, `jcAlert(opts) → Promise`, `jcToast(message, 'success'|'warning'|'error'|'info')`.
- Formats: PHP `jcMoney`, `jcMoneyCompact`, `jcDate`, `jcDateTime`, `jcTime`, `jcInitials` / JS `jcFormat.money|moneyCompact|number|pct|date|time|dateTime`.
- Tooltips: `[data-jc-tip]` (icon buttons' `title` is converted automatically).
- Added in Phases 5–7: `.jc-hero` (number block + sparkline), `.jc-choice(s)`, `.jc-drop` (+ `.jc-drop-preview`), `.jc-file-chip`, `.jc-progress > span.is-success|is-warning`, `.jc-kv` (label/value pairs), `.jc-week` (7-day list), `.jc-cal` (month grid / hour grid, events `.jc-cal-ev.is-{info|success|warning|danger|accent|neutral}`), `.jc-heat`, `.jc-setting`, `.jc-standalone` (full pages outside a shell), `.jc-card-footer--split`, `.jc-form-actions`, `.jc-col-check`, `data-priority="mid"` (hidden below 1440px).

Icon map (FA 6.5.1 solid; one icon per meaning): member fa-user · members fa-users · trainer fa-dumbbell ·
branch fa-building · admin fa-user-shield · payment fa-credit-card · amount fa-peso-sign · attendance
fa-clipboard-check · check-in fa-right-to-bracket · session fa-calendar-check · schedule fa-calendar-days ·
feedback fa-comment-dots · rating fa-star · positive fa-face-smile · neutral fa-face-meh · negative
fa-face-frown · reports fa-chart-line · analytics fa-chart-pie · notifications fa-bell · email fa-envelope ·
phone fa-phone · audit trail fa-clock-rotate-left · settings fa-gear · pending fa-clock · expiring
fa-hourglass-half · RFID fa-id-card · health fa-heart-pulse · PDF fa-file-pdf · dashboard fa-gauge-high.
Actions: view fa-eye · edit fa-pen-to-square · delete fa-trash-can · add fa-plus · approve fa-check · reject
fa-circle-xmark · block/terminate fa-ban · renew fa-rotate · assign fa-user-plus · verify fa-circle-check ·
export fa-file-export · print fa-print · download fa-download · upload fa-upload · send fa-paper-plane ·
filter fa-filter · search fa-magnifying-glass · close fa-xmark · more fa-ellipsis-vertical · logout
fa-right-from-bracket. States: success fa-circle-check · warning fa-triangle-exclamation · error
fa-circle-exclamation · info fa-circle-info. Detail-view sections: Personal information fa-user ·
Membership fa-id-card · Activity fa-chart-line · Health fa-heart-pulse · Documents fa-file-pdf · Upcoming
sessions fa-calendar-check · Trainer profile fa-dumbbell · Workload fa-calendar-check · Payment details
fa-credit-card.

## Decisions (made without asking — "least change")

1. Scoping: PM/BA shells get `class="jc-staff"` on `<html>`; every rule whose class name trainer/member also
   use (`.jc-btn`, `.jc-modal*`, `.jc-input`, `.jc-label`, `.jc-form-*`, `.jc-info-box`, Bootstrap overrides) is
   scoped under it, and jc-ui.js only changes behaviour (modal move, auto-init) on `.jc-staff` pages.
2. `jc-modal.css` stays the frozen legacy skin for the trainer/member pages that link it (they must not
   change). The new `.jc-modal` lives in jc-ui.css under `.jc-staff` and wins by specificity; PM/BA stop
   linking jc-modal.css in Phase 7 once no SweetAlert/legacy class is left there.
3. Detail views use the spec's `lg` (800px) size; the master was 580px.
4. Spec numbers win over the master where they conflict: title 16/600 (master 19/700), close button radius
   8 (master round), detail label 12px/500 sentence case (master 11.5px uppercase), animation 150ms ease
   scale .98 (master overshoot). Kept from the master: brand header + two decorative circles (now
   `--jc-brand → --jc-brand-hover`), centred avatar/name/code/badge block, brand-barred uppercase section titles,
   boxed 2-column values, right-aligned footer, backdrop rgba(0,0,0,.5) + blur 6px.
5. Icon policy: no icon in modal titles or form-section titles (hidden in CSS for legacy markup and removed
   as pages are touched); one muted icon per detail-view section title.
6. jcConfirm/jcAlert use the modal shell without the red header (icon circle + title + text + footer) and
   stay a centred card on phones instead of going full screen.
7. `tests/` is denied over HTTP; added a `<Files "ui_kit.php">` exception (the page itself requires a PM/BA
   login and reads no data).
8. Card headers have a hairline divider; `.jc-stat-grid--3` added so three tiles don't leave an empty slot.
9. Leftover Bootstrap `.badge.bg-*` in PM/BA are restyled as token pills (no dot) until each page moves to
   `jcStatusBadge`.
10. Visual Page Builder (page_builder.php, pb_edit.js, partials/media_picker.php) is not in the listed PM
    pages and is a full-bleed editor, so it is left out of the rollout; its sidebar item stays.
11. Sidebar icons not in the map: Visual Page Builder keeps fa-layer-group; BA "Approve Members" = fa-clock
    (pending); "Feedback & Ratings" = fa-star (rating) and "Feedback Intelligence" = fa-comment-dots
    (feedback); BA "Announcements" (notifications.php) = fa-bell (it is the page the header bell links to).
    PM "Overview/Management/…" section labels kept.
12. PM had no bell. The shared header shows one for both roles; for PM it is a read-only list of the PM's
    in-app notifications (one extra SELECT, no writes) with a "Go to Communications" link. BA keeps its
    mark-read / select / delete actions (same endpoints and JS).
13. Header title: PM keeps its fixed org name, BA keeps the per-page title + branch subtitle (both `#headerTitle`).
14. Logout in both shells (sidebar item) uses `jcLogout()` = jcConfirm then `../logout.php`
    (same flow as the old SweetAlert confirm). Since 2026-10-07 the header has no user chip/menu:
    who is signed in shows once, in the sidebar profile card under the logo (`.jc-sb-profile`), and
    the header's right end shows today's date and time — `jcHeaderClockHtml()` in ui_header.php
    (APP_TIMEZONE, kept current by jc-ui.js `[data-jc-clock]`), also used by the trainer and member
    top bars (`'member'` = pill variant). PM "Communications" sits in its own Communication group.
15. Content padding moved to the 4px grid: 24px desktop, 16px below 768px (was 28/18/14/10).
16. Feedback layout is built only from existing functions (anSatisfaction, rptFeedbackSummary,
    rptTrainer/GymFeedbackAggregate, rptTrainerFeedbackTable, rptFeedbackUnionSql). The feedback table pages on the
    server; its sentiment / trainer / rating / search / theme filters are WHERE clauses on the same union (theme =
    the same keyword lexicon fiExtractThemeHits uses). "Negative" uses the app's negative rule (rating ≤ 2 or
    negative sentiment) so the filtered count equals the Negative KPI.
17. KPI "Positive %" (scored rows, gym + trainer, rptFeedbackSummary) is new on BA Satisfaction; BA Satisfaction's
    "Negative, last 7 days" tile and "Recent negative feedback" list are replaced by the Negative KPI + the feedback
    table's Negative filter (the dashboard tile keeps the 7-day count).
18. PM Feedback Intelligence: its 4 tabs became one page (shared layout, flagged table, then "Intelligence tools":
    latest-week satisfaction + participation, AI monthly summary, gym trend, weekly volume, trainer roster — same API
    calls). The old "Negative alerts (recent)" KPI and alert cards are covered by the Negative KPI/filter. Deep links:
    ?tab=alerts → Negative filter, ?tab=suspicious → flagged table. Default period Last 6 months (Analytics keys).
19. Trainer ranking "trend" = average rating vs the previous period of the same length (Analytics: its comparison
    window). Average-rating delta on the KPI uses the same window.
20. Analytics' Range select became the shared period pills for every tab (PM + BA); Compare/Branch stay selects.
21. Dashboard "Needs Attention" tiles (PM + BA) became .jc-stat tiles (same counts, windows, links); BA's pending
    approval decrement now updates the .jc-stat value.
22. trainer_feedback: sort dropdown replaced by sortable headers; testimonial cards → table; row actions use
    fa-eye-slash / fa-eye for Hide / Unhide (not in the map) and fa-plus for "Make testimonial".
23. PM members: the old client filter pills became server filters (branch, status) with the same WHERE clauses;
    "Pending" status is not offered (the old page normalised it away too).
24. PM payments: payment-method icon helper removed (method shown as text); a refused process/verify shows
    jcAlert (the PM must read the reason), success shows jcToast. View modal adds "Verified at" when set.
25. PM shell `showNotification(msg)` is kept as a name but now calls jcToast (the Bootstrap toast is gone).
26. Table column priority `data-priority="mid"` (hidden below 1440px) added so wide tables fit at 1280 without
    sideways scrolling; used for secondary columns that are also in the row's view modal (codes, contact,
    specialization/experience, plan/method/verified-by).
27. Stat tiles on phones (<576px) are compact two-up; an odd last tile spans the row.
28. Trainer activate/deactivate row actions: fa-check / fa-ban (the old play/pause icons are not in the map).
29. PM branches: the card grid became a table (same fields, same AJAX actions). After add/edit/delete the page reloads
    instead of patching cards in place. Add success is a jcAlert (it shows the generated admin email), edit/delete
    success a toast, a refused delete a jcAlert. "City *" lost its asterisk: only name and code were ever enforced.
    The emoji in the server's add message was dropped.
30. PM admins: the edit button used to embed the whole users row (incl. password hash / reset token) in the page;
    it now embeds only the six fields the edit form uses.
31. Shell `submitModalForm` (only used by Edit admin) was broken before the sprint: it called an undefined
    `showGlobalLoader()` and left the submit button's name (`edit_admin`) out of the POST, so edits never saved.
    Fixed (button spinner instead of the loader; the submitter is appended); the page's success/error alert in the
    POST response is shown as a toast.
32. Audit trail: action badges use jc-badge variants by outcome (created/approved = success, removed/rejected =
    danger, changed = warning, assignment/communication = info, other = neutral); row tints, the row-number column and
    the Filter/Reset buttons were dropped (filters apply on change; empty state offers Clear filters). Rows per page
    10/25/50 (was fixed 25, still the default). `.jc-stat-grid--5` added for its five tiles.
33. Communications: the recent-announcements cards became a table (same 20 rows, message clamped to 2 lines,
    photo as a 40px thumbnail). The page's `window._commPageInit` guard was removed: it stopped the title counter and
    photo drag-and-drop from re-attaching when the page was opened a second time in the SPA. New shared components:
    `.jc-choice`/`.jc-choices` (radio/checkbox cards), `.jc-drop` (image drop zone), `.jc-stack`, `.jc-prewrap`.
34. Settings: the script is one IIFE (its top-level `let plansData` / `const Toast` threw on a second SPA visit and it
    replaced `window.showNotification` for every later page). After `Create backup` the fragment reloads on the Backup
    tab (`settings.php?tab=backup`) instead of reloading the whole shell. `deletePlan` compared ids with `===`
    (string vs number) so delete never opened; it now compares numerically like `editPlan`. New: `.jc-setting`,
    `.jc-input--narrow`, `.jc-list`, `.jc-form-narrow`.
35. Reports: summary tables (by plan / method / branch, plan distribution, ML insights) are static .jc-table with totals,
    no search or pager (2–6 rows) — logged exception. Long lists (new, expired, no-visit members, per-trainer tables)
    are client tables with search + pager; Transactions and Feedback keep their 25-row server paging (same queries,
    no search added). Print shows every row and column of the client tables and forces the light theme for the
    duration of the print (charts re-theme through jc:themechange), replacing the per-chart print redraw.
    The old print CSS hid the PM shell's content (it kept only `.content-area`, fine, but the new shell nests
    `#content-area` in `.content-area-wrapper`); rebuilt and checked with a simulated print at A4 width.
36. `jcInit` now scrolls the selected pill / tab into view in any strip that scrolls sideways (phones).
37. Analytics: Compare became a select next to Branch (`Compare: …` / `No comparison`); every option is a URL, so
    the hidden anApply form is gone. KPI tiles take icons from the map (the builders' fa-sack-dollar / fa-door-open
    are not in it). `jcChart` now themes every scale (`y1` for the dual-axis branch chart). Heatmap = new `.jc-heat`.
38. PM dashboard: the "All branches" tag on every tile became one page subtitle (with the same tooltip); branch-table
    check-in pills are plain numbers (their high/mid/low colours carried no threshold meaning); Expiring soon is a
    client table (5 per page, search); the AI verdict is a .jc-alert coloured by verdict. New `.jc-hero`.
39. PM shell keeps its legacy `--red/--surface/…` token block, the Bootstrap dark re-pointing rules and the
    page-builder modal (#pbBlockModal) + `.pb-*` styles: the Visual Page Builder (out of scope, decision 10) uses them.
    `jc-modal.css` stays linked until Phase 7 for the same reason.
40. BA members: the Terminate reason picker (a SweetAlert select) became a small master-template modal; the
    registration / reactivation confirmations are jcConfirm dialogs with a summary grid; step errors show in the
    modal's banner instead of a popup. Trainer-load colours in the assign picker are badges (success / warning / danger
    at 80% / 100% of TRAINER_MEMBER_CAP_DISPLAY). Emoji in plan options (star, fire) became words (Premium, Promo).
    Coordinated with a parallel session (jc-5c) that added gender/birthdate/address/relationship + body-unit fields to
    Add Member the same day — all kept.
41. BA attendance: summary tiles show today; the most-active-member banner is a .jc-alert; the Print button now prints
    only the records (report print layout: header with branch + range, no shell).
42. BA approve members: the list query is the same as getPendingMembers() plus filters and LIMIT, and it is always
    locked to the session branch (getPendingMembers(null) returned every branch when a BA had no branch). Status and
    trainer filters are not offered — every row is Pending and has no trainer. The Branch column was dropped (always the
    BA's branch); the stat row shows pending count + oldest request. Only the current page's payments are enriched.

43. BA announcements: the card feed became a client table (search, audience + pinned filters; the per-audience counts moved
    into the audience filter's options; tiles = active / pinned / unread inquiries). Rows get View (new detail modal: full
    message, photo, expiry, seen count) plus Pin/Delete; Pin/Delete are hidden on system-wide (PM) announcements because the
    server only changes the BA's own branch rows (they silently did nothing). Compose errors show inside the modal; priority
    options lost their emoji; the Pinned tile moves ±1 (the server's pinned_count leaves out system-wide ones). The page's
    tab switcher no longer overwrites `window.switchTab` (the Add Member modal and the shell's quick action call it).
    `?tab=inquiries` opens the inquiries tab. Template text (announcement_templates.php, shared with PM) keeps its emoji: it is message content.
44. BA sessions: the calendar is a new shared `.jc-cal` component (month grid; week = hour grid + an all-day row for
    time-off). The events feed (sessions_ajax.php, unchanged) sends emoji-prefixed titles and hex colours; the page strips the
    emoji and colours events from tokens by type/status (scheduled = info, confirmed/completed = success, no-show = warning,
    cancelled/rescheduled = neutral — cancelled was red; venue = accent; approved time-off = brand, pending = warning), and the
    legend now says so (it showed one colour for every session). Phones: events become colour bars, tapping a day opens its
    list (sorted by time). Venue form errors show in the modal. The page's document-level Escape handler (re-added on every
    visit) was dropped — Bootstrap closes the modals. Prev/next still move by month in week view (unchanged).
45. BA assign_trainer.php / manual_assign.php are full pages outside the SPA and nothing links to them. They stay standalone
    (new `.jc-standalone` wrapper, `html.jc-staff`) with a "Back to dashboard" link; their old sidebars were dropped — most
    of those links opened SPA fragments as bare pages (and "Create Schedule" pointed to a file that does not exist). Emoji in
    recommendation badges / trainer options (★, ⚠️) became words ("Primary", "over cap"); the member-cap load bar uses the
    decision-40 thresholds (80% / 100%), manual_assign keeps its hours thresholds (50% / 80%). Bulk assign posts a hidden
    `bulk_assign` field so the confirmed submit still reaches the same handler. New: `.jc-kv`, `.jc-card-footer--split`,
    `.jc-col-check`; `.jc-form-actions` is now a flex row on its own.
46. BA dashboard: mirrors the PM dashboard's components (decision 38): the "Your branch" tag on every section became the page
    subtitle (with the same tooltip); today's schedule and access logs are client tables (5 rows per page); the old hover-lift
    and uppercase table headers went with the legacy CSS. The shell's error view on a failed page load is a `.jc-empty`.
    Removed shell functions were dead: the pages loaded into the shell define their own (members.php, trainers.php), and the
    shell copies pointed at elements that no longer exist (`.spec-container`, `#editTrainerModal`).
47. jc-modal.css: unlinked from the BA shell after a computed-style diff of every BA page (with vs without it) — the few
    properties only it supplied (tab gap, password-toggle padding, spec-picker checkbox size/cursor/nowrap, prof-select
    offset, tab overflow) now live in jc-ui.css under `.jc-staff`; spec groups use the container's 16px gap instead of an
    extra 15px margin. The PM shell keeps it: the Visual Page Builder (out of scope, decision 10) is styled by it.
48. Unused assets moved to backups/deprecated/ (the project's convention) instead of deleted: pm-stat-tile.css,
    dashboard-shared.css, admin.css (no page links them) and jc-chart-theme.js (nothing loads it). jc-pie-percent.js stays —
    the trainer dashboard uses it. Unused `.jc-staff` legacy aliases were removed from jc-ui.css (Bootstrap `.badge.bg-*` and
    unused `.btn-*` mappings, `.jc-detail-item/.jc-dl/.jc-dv`, `.jc-metric-*`, `.jc-modal--delete`, `.jc-btn--blue/green/yellow/
    outline`, `.jc-info-box--green/red/yellow`, `.jc-hint`, `.jc-spec-error`, `.jc-modal-close--dark`).
49. UI emoji: BA member-registration / reactivation result messages lost their ✅ ⚠️ ⏳ prefixes (text kept); "4 ★" in
    Feedback Intelligence's flagged list → fa-star; the feedback rating filter and distribution chart say "5 stars".
    PM shell: the session-expired overlay is a jcAlert (same text, same 3 s redirect), the failed-load view a `.jc-empty`.
## Issues / notes

- BA trainer_schedule.php was unreachable (nothing linked to it) while the shared Schedule modal always shows its fallback
  (get_trainer_schedule.php does not exist). BA trainers' "View schedule" now opens trainer_schedule.php; PM keeps the
  modal (the page is locked to the BA's branch). The sidebar has no item for this page, so nothing is highlighted on it.

- PM trainers.php `toggle_trainer`, BA trainers.php add/edit/toggle, BA notifications.php / sessions_ajax.php actions and BA assign_trainer.php / manual_assign.php POSTs have no CSRF check (pre-existing; not changed per the no-behaviour-change rule). PM branches.php checks CSRF on every action since 2026-10-05.

- `get_trainer_schedule.php` does not exist in project_manager/ or brand_ambassador/, so the Schedule modal
  always shows the "no upcoming sessions" fallback. Pre-existing; behaviour kept.
- BA trainers.php / approve_members.php each moved their own modals to `<body>` by hand, leaving stale
  copies on revisit; replaced by `jcAdoptModals` as those pages are rolled out.
- BA assign_trainer.php and manual_assign.php are not linked from anywhere (sidebar, pages) — pre-existing; restyled anyway.
- sessions.php: in week view, previous/next still jump a month (pre-existing behaviour, kept).
- The same BA shell and PM shell share no content-area error/session-expired helper; only the PM shell redirects on a dead session.
