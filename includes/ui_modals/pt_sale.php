<?php
// ============================================================
// Shared "Sell PT package" dialog — BA Payments ("Sell PT package") and BA
// Members (a member row's action, member picked already).
//
//   jcPtSaleOpen({ memberId?, onDone?(res) })
//
// A checkout in five steps, with the bill beside it:
//   1 Member     search (Active, admitted, this branch)
//   2 Package    a package (1 / 12 / 30 / 60 sessions…) for 1–12 months, or any number
//                of sessions at the rate of the biggest package that fits — the same rule
//                as the server (includes/pt_packages.php jcPtQuote), which prices it again
//   3 Trainer    cards: the member's own trainer, who's on leave, how many clients
//   4 Discount   the PM's list ("Senior citizen — 20% off": the % and ₱ show at once) or
//                an "Other" one within the BA's limit (includes/ui_adjust.php)
//   5 Payment    cashless method, reference / approval code, proof for GCash and bank
// The summary card is the receipt: member, package, trainer, price, discount, total due.
// The sale is paid on the spot, so the package starts at once: the trainer becomes the
// member's trainer, and both are notified (brand_ambassador/pt_packages_ajax.php).
// Fragment scripts re-run on every page visit, so the handlers live on window._jcPt
// and the document listeners are bound once.
// ============================================================
require_once __DIR__ . '/../ui_adjust.php';
require_once __DIR__ . '/../payment_proofs.php';
$ptMethodLabel = ['GCash' => 'GCash', 'Bank Transfer' => 'Bank transfer', 'Credit Card' => 'Credit card', 'Debit Card' => 'Debit card'];
$ptMethodIcon  = ['GCash' => 'fa-mobile-screen-button', 'Bank Transfer' => 'fa-building-columns', 'Credit Card' => 'fa-credit-card', 'Debit Card' => 'fa-money-check'];
?>
<?= jcAdjustAssets() ?>
<style>
#ptSaleModal .modal-dialog { max-width: 1100px; }
#ptSaleModal .pt-layout { display: grid; grid-template-columns: minmax(0, 1fr) 330px; gap: var(--jc-space-6); align-items: start; }
@media (max-width: 991.98px) { #ptSaleModal .pt-layout { grid-template-columns: 1fr; } }
#ptSaleModal .pt-steps { display: flex; flex-direction: column; min-width: 0; }
#ptSaleModal .pt-step { display: flex; flex-direction: column; gap: var(--jc-space-3); padding: var(--jc-space-5) 0; }
#ptSaleModal .pt-step:first-child { padding-top: 0; }
#ptSaleModal .pt-step + .pt-step { border-top: 1px solid var(--jc-border); }
#ptSaleModal .pt-step-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
#ptSaleModal .pt-step-title { display: flex; align-items: center; gap: 10px; margin: 0; font-size: var(--jc-fs-card); font-weight: 600; color: var(--jc-text); }
#ptSaleModal .pt-step-no { width: 24px; height: 24px; border-radius: 50%; flex: none; display: inline-flex; align-items: center; justify-content: center;
                           background: var(--jc-surface-2); color: var(--jc-muted); font-size: 12px; font-weight: 700; transition: background-color var(--jc-ease), color var(--jc-ease); }
#ptSaleModal .pt-step.is-done .pt-step-no { background: var(--jc-brand); color: #fff; }
#ptSaleModal .pt-step.is-done .pt-step-no::before { content: '\f00c'; font: 900 11px 'Font Awesome 6 Free'; }
#ptSaleModal .pt-step.is-done .pt-step-no span { display: none; }

/* 1 · member */
#ptSaleModal .pt-who { position: relative; }
#ptSaleModal .pt-results { position: absolute; left: 0; right: 0; top: 100%; z-index: 6; margin-top: 4px; max-height: 260px; overflow: auto;
                           background: var(--jc-surface); border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); box-shadow: var(--jc-shadow-float); }
#ptSaleModal .pt-result { display: flex; justify-content: space-between; gap: 10px; width: 100%; padding: 9px 12px; border: 0; background: transparent;
                          text-align: left; font: inherit; font-size: var(--jc-fs-sm); color: var(--jc-text); cursor: pointer; }
#ptSaleModal .pt-result:hover, #ptSaleModal .pt-result.is-active { background: var(--jc-surface-2); }
#ptSaleModal .pt-result small { color: var(--jc-muted); }
#ptSaleModal .pt-member { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface-2); }
#ptSaleModal .pt-member .jc-avatar { width: 38px; height: 38px; background: var(--jc-brand-tint); color: var(--jc-brand-text); font-size: 13px; }
#ptSaleModal .pt-member-text { flex: 1; min-width: 0; }
#ptSaleModal .pt-member b { display: block; }
#ptSaleModal .pt-member small { color: var(--jc-muted); font-size: var(--jc-fs-xs); }
#ptSaleModal .pt-now { display: flex; align-items: flex-start; gap: 8px; margin: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); }
#ptSaleModal .pt-now i { margin-top: 3px; }
#ptSaleModal .pt-now.is-warn { color: var(--jc-warning-text); }

/* 2 · package */
#ptSaleModal .pt-pkgs { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
#ptSaleModal .pt-pkg { position: relative; display: flex; flex-direction: column; gap: 3px; padding: 12px 14px; border: 1.5px solid var(--jc-border);
                       border-radius: var(--jc-radius); background: var(--jc-surface); cursor: pointer; text-align: left; font: inherit; color: var(--jc-text);
                       transition: border-color var(--jc-ease), box-shadow var(--jc-ease), background-color var(--jc-ease); }
#ptSaleModal .pt-pkg:hover { border-color: var(--jc-faint); }
#ptSaleModal .pt-pkg[aria-pressed="true"] { border-color: var(--jc-brand); background: var(--jc-brand-soft); box-shadow: 0 0 0 3px var(--jc-brand-tint); }
#ptSaleModal .pt-pkg-n { font-size: 22px; font-weight: 800; line-height: 1.1; font-variant-numeric: tabular-nums; }
#ptSaleModal .pt-pkg-n small { font-size: var(--jc-fs-sm); font-weight: 500; color: var(--jc-muted); margin-left: 3px; }
#ptSaleModal .pt-pkg-price { font-size: var(--jc-fs-body); font-weight: 700; font-variant-numeric: tabular-nums; }
#ptSaleModal .pt-pkg-sub { color: var(--jc-muted); font-size: var(--jc-fs-xs); }
#ptSaleModal .pt-pkg-save { align-self: flex-start; margin-top: 5px; padding: 1px 8px; border-radius: var(--jc-radius-pill);
                            background: var(--jc-success-tint); color: var(--jc-success-text); font-size: 11px; font-weight: 700; white-space: nowrap; }
#ptSaleModal .pt-qty { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border-radius: var(--jc-radius); background: var(--jc-surface-2); }
#ptSaleModal .pt-qty-label { font-size: var(--jc-fs-sm); font-weight: 600; color: var(--jc-text); margin-right: 4px; }
#ptSaleModal .pt-stepper { display: inline-flex; align-items: center; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface); overflow: hidden; }
#ptSaleModal .pt-stepper button { width: 34px; height: 34px; border: 0; background: transparent; color: var(--jc-text); cursor: pointer; font-size: 13px; }
#ptSaleModal .pt-stepper button:hover:not(:disabled) { background: var(--jc-surface-2); }
#ptSaleModal .pt-stepper button:disabled { color: var(--jc-faint); cursor: default; }
#ptSaleModal .pt-stepper input { width: 58px; height: 34px; border: 0; border-left: 1px solid var(--jc-border); border-right: 1px solid var(--jc-border);
                                 text-align: center; font: 700 var(--jc-fs-body)/1 inherit; color: var(--jc-text); background: transparent; -moz-appearance: textfield; }
#ptSaleModal .pt-stepper input::-webkit-outer-spin-button, #ptSaleModal .pt-stepper input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
#ptSaleModal .pt-qty-sum { flex-basis: 100%; margin: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); font-variant-numeric: tabular-nums; }
#ptSaleModal .pt-qty-sum b { color: var(--jc-text); }

/* 3 · trainer */
#ptSaleModal .pt-trainers { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
#ptSaleModal .pt-trainer { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1.5px solid var(--jc-border); border-radius: var(--jc-radius);
                           background: var(--jc-surface); cursor: pointer; text-align: left; font: inherit; color: var(--jc-text); min-width: 0;
                           transition: border-color var(--jc-ease), box-shadow var(--jc-ease), background-color var(--jc-ease); }
#ptSaleModal .pt-trainer:hover { border-color: var(--jc-faint); }
#ptSaleModal .pt-trainer[aria-pressed="true"] { border-color: var(--jc-brand); background: var(--jc-brand-soft); box-shadow: 0 0 0 3px var(--jc-brand-tint); }
#ptSaleModal .pt-trainer .jc-avatar { width: 42px; height: 42px; font-size: 14px; }
#ptSaleModal .pt-trainer-text { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
#ptSaleModal .pt-trainer-name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#ptSaleModal .pt-trainer-sub { font-size: var(--jc-fs-xs); color: var(--jc-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#ptSaleModal .pt-trainer-tags { display: flex; gap: 4px; flex-wrap: wrap; }
#ptSaleModal .pt-tag { padding: 1px 7px; border-radius: var(--jc-radius-pill); font-size: 11px; font-weight: 600; background: var(--jc-surface-2); color: var(--jc-muted); }
#ptSaleModal .pt-tag.is-current { background: var(--jc-brand-tint); color: var(--jc-brand-text); }
#ptSaleModal .pt-tag.is-leave { background: var(--jc-warning-tint); color: var(--jc-warning-text); }
#ptSaleModal .pt-trainer-help { margin: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); }
#ptSaleModal .pt-trainer-help.is-warn { color: var(--jc-warning-text); }

/* 4 · discount: the summary card is the bill, so the control's own table stays hidden; the step title is its label */
#ptSaleModal #ptAdj .jc-adj-bill { display: none; }
#ptSaleModal #ptAdj .jc-adj-head { justify-content: flex-start; }
#ptSaleModal #ptAdj .jc-adj-head > .jc-label { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

/* 5 · payment */
#ptSaleModal .pt-methods .jc-pill { gap: 6px; }
#ptSaleModal .pt-methods .jc-pill i { font-size: 12px; }

/* the receipt */
#ptSaleModal .pt-sum { position: sticky; top: 0; display: flex; flex-direction: column; border: 1px solid var(--jc-border); border-radius: var(--jc-radius); background: var(--jc-surface); overflow: hidden; }
#ptSaleModal .pt-sum-head { padding: 14px 16px; background: #111827; color: #fff; }
#ptSaleModal .pt-sum-head small { display: block; color: #cbd5e1; font-size: var(--jc-fs-xs); text-transform: uppercase; letter-spacing: .06em; font-weight: 600; }
#ptSaleModal .pt-sum-head b { display: block; font-size: var(--jc-fs-card); margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#ptSaleModal .pt-sum-head span { font-size: var(--jc-fs-xs); color: #cbd5e1; }
#ptSaleModal .pt-sum-body { padding: 14px 16px; display: flex; flex-direction: column; gap: 12px; }
#ptSaleModal .pt-sum-row { display: flex; align-items: flex-start; gap: 10px; font-size: var(--jc-fs-sm); }
#ptSaleModal .pt-sum-row > i { width: 16px; margin-top: 3px; color: var(--jc-muted); text-align: center; }
#ptSaleModal .pt-sum-row b { display: block; color: var(--jc-text); }
#ptSaleModal .pt-sum-row small { color: var(--jc-muted); font-size: var(--jc-fs-xs); }
#ptSaleModal .pt-sum-row .is-empty { color: var(--jc-faint); font-weight: 400; }
#ptSaleModal .pt-bill { width: 100%; border-collapse: collapse; font-size: var(--jc-fs-sm); font-variant-numeric: tabular-nums; }
#ptSaleModal .pt-bill td { padding: 6px 0; vertical-align: top; }
#ptSaleModal .pt-bill td:last-child { text-align: right; white-space: nowrap; font-weight: 600; padding-left: 12px; }
#ptSaleModal .pt-bill small { display: block; color: var(--jc-muted); font-size: var(--jc-fs-xs); font-weight: 400; }
#ptSaleModal .pt-bill tr.is-minus td:last-child { color: var(--jc-success-text); }
#ptSaleModal .pt-bill tr.is-plus td:last-child { color: var(--jc-warning-text); }
#ptSaleModal .pt-bill tr.is-total td { border-top: 1px dashed var(--jc-border); padding-top: 10px; font-size: 18px; font-weight: 800; color: var(--jc-text); }
#ptSaleModal .pt-save { display: inline-flex; align-items: center; gap: 6px; align-self: flex-start; padding: 3px 10px; border-radius: var(--jc-radius-pill);
                        background: var(--jc-success-tint); color: var(--jc-success-text); font-size: var(--jc-fs-xs); font-weight: 700; }
#ptSaleModal .pt-sum-foot { padding: 12px 16px; border-top: 1px solid var(--jc-border); background: var(--jc-surface-2); font-size: var(--jc-fs-xs); color: var(--jc-muted); }
</style>
<div class="modal fade" id="ptSaleModal" tabindex="-1" aria-hidden="true" aria-labelledby="ptSaleTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="ptSaleTitle">Sell PT package</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <div class="jc-alert jc-alert--danger" id="ptErr" hidden style="margin-bottom:var(--jc-space-4)"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div id="ptErrText"></div></div>
                <div class="pt-layout">
                    <div class="pt-steps">
                        <!-- 1 · Member -->
                        <section class="pt-step" data-pt-step="member" aria-labelledby="ptStepMember">
                            <div class="pt-step-head"><h3 class="pt-step-title" id="ptStepMember"><span class="pt-step-no"><span>1</span></span>Member</h3></div>
                            <div class="pt-who" id="ptWho">
                                <label class="jc-sr-only" for="ptWhoInput">Member</label>
                                <input type="search" class="jc-input" id="ptWhoInput" autocomplete="off" placeholder="Search by name or member code" aria-controls="ptResults" aria-autocomplete="list">
                                <div class="pt-results" id="ptResults" role="listbox" hidden></div>
                            </div>
                            <div class="pt-member" id="ptMember" hidden>
                                <span class="jc-avatar" id="ptMemberAvatar" aria-hidden="true"></span>
                                <div class="pt-member-text"><b id="ptMemberName"></b><small id="ptMemberMeta"></small></div>
                                <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" id="ptChange">Change</button>
                            </div>
                            <p class="pt-now" id="ptNow" hidden></p>
                        </section>

                        <!-- 2 · Package -->
                        <section class="pt-step" data-pt-step="package" aria-labelledby="ptStepPackage">
                            <div class="pt-step-head">
                                <h3 class="pt-step-title" id="ptStepPackage"><span class="pt-step-no"><span>2</span></span>Package</h3>
                                <div class="jc-pills" role="group" aria-label="How to sell">
                                    <button type="button" class="jc-pill" data-pt-mode="package" aria-pressed="true">Packages</button>
                                    <button type="button" class="jc-pill" data-pt-mode="custom" aria-pressed="false">Custom sessions</button>
                                </div>
                            </div>
                            <div data-pt-panel="package">
                                <div class="pt-pkgs" id="ptPkgs" role="group" aria-label="PT packages"></div>
                                <div class="pt-qty" id="ptMonthsBox" hidden style="margin-top:10px">
                                    <span class="pt-qty-label" id="ptMonthsLbl">How many months?</span>
                                    <div class="jc-pills" role="group" aria-labelledby="ptMonthsLbl" id="ptMonthChips">
                                        <?php foreach ([1, 2, 3, 4, 6, 12] as $n): ?><button type="button" class="jc-pill" data-pt-months="<?= $n ?>" aria-pressed="<?= $n === 1 ? 'true' : 'false' ?>"><?= $n ?></button><?php endforeach; ?>
                                    </div>
                                    <div class="pt-stepper" role="group" aria-label="Months">
                                        <button type="button" data-pt-step-m="-1" aria-label="One month less"><i class="fa-solid fa-minus" aria-hidden="true"></i></button>
                                        <input type="number" id="ptMonths" min="1" max="12" step="1" value="1" inputmode="numeric" aria-label="Months">
                                        <button type="button" data-pt-step-m="1" aria-label="One month more"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>
                                    </div>
                                    <p class="pt-qty-sum" id="ptMonthsSum"></p>
                                </div>
                            </div>
                            <div data-pt-panel="custom" hidden>
                                <div class="pt-qty">
                                    <span class="pt-qty-label" id="ptCustomLbl">How many sessions?</span>
                                    <div class="jc-pills" role="group" aria-labelledby="ptCustomLbl" id="ptCustomChips">
                                        <?php foreach ([5, 8, 10, 16, 20, 24] as $n): ?><button type="button" class="jc-pill" data-pt-custom="<?= $n ?>" aria-pressed="false"><?= $n ?></button><?php endforeach; ?>
                                    </div>
                                    <div class="pt-stepper" role="group" aria-label="Sessions">
                                        <button type="button" data-pt-step-c="-1" aria-label="One session less"><i class="fa-solid fa-minus" aria-hidden="true"></i></button>
                                        <input type="number" id="ptCustom" min="1" max="200" step="1" value="" inputmode="numeric" placeholder="0" aria-label="Sessions">
                                        <button type="button" data-pt-step-c="1" aria-label="One session more"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>
                                    </div>
                                    <p class="pt-qty-sum" id="ptCustomSum">Priced at the per-session rate of the biggest package that fits.</p>
                                </div>
                            </div>
                        </section>

                        <!-- 3 · Trainer -->
                        <section class="pt-step" data-pt-step="trainer" aria-labelledby="ptStepTrainer">
                            <div class="pt-step-head">
                                <h3 class="pt-step-title" id="ptStepTrainer"><span class="pt-step-no"><span>3</span></span>Trainer</h3>
                                <input type="search" class="jc-input" id="ptTrainerSearch" placeholder="Find a trainer" style="max-width:220px" hidden aria-label="Find a trainer">
                            </div>
                            <div class="pt-trainers" id="ptTrainers" role="group" aria-label="Trainers"></div>
                            <p class="pt-trainer-help" id="ptTrainerHelp">The trainer books every session with the member.</p>
                        </section>

                        <!-- 4 · Discount -->
                        <section class="pt-step" data-pt-step="discount" aria-labelledby="ptStepDiscount">
                            <div class="pt-step-head"><h3 class="pt-step-title" id="ptStepDiscount"><span class="pt-step-no"><span>4</span></span>Discount</h3></div>
                            <?= jcAdjustFields('ptAdj', 'Discount or extra charge', 'pt') ?>
                        </section>

                        <!-- 5 · Payment -->
                        <section class="pt-step" data-pt-step="payment" aria-labelledby="ptStepPayment">
                            <div class="pt-step-head"><h3 class="pt-step-title" id="ptStepPayment"><span class="pt-step-no"><span>5</span></span>Payment</h3></div>
                            <div class="jc-pills pt-methods" role="group" aria-label="Payment method" id="ptMethods">
                                <?php foreach (JC_STAFF_PAYMENT_METHODS as $i => $m): ?>
                                <button type="button" class="jc-pill" data-pt-method="<?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><i class="fa-solid <?= $ptMethodIcon[$m] ?? 'fa-wallet' ?>" aria-hidden="true"></i><?= htmlspecialchars($ptMethodLabel[$m] ?? $m, ENT_QUOTES, 'UTF-8') ?></button>
                                <?php endforeach; ?>
                            </div>
                            <div class="jc-form-grid">
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ptRef"><span id="ptRefLabel">Reference number</span> <span class="jc-required">*</span></label>
                                    <input type="text" class="jc-input" id="ptRef" maxlength="100" autocomplete="off" placeholder="e.g. 1009 223 4471">
                                </div>
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ptDate">Payment date <span class="jc-required">*</span></label>
                                    <input type="date" class="jc-input" id="ptDate" max="<?= date('Y-m-d') ?>">
                                </div>
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ptProof">Proof of payment <span class="jc-required" id="ptProofReq">*</span></label>
                                    <input type="file" class="jc-input" id="ptProof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf">
                                    <p class="jc-help" id="ptProofHelp">Screenshot or PDF, up to 5 MB.</p>
                                </div>
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ptNotes">Notes</label>
                                    <input type="text" class="jc-input" id="ptNotes" maxlength="500" placeholder="Optional">
                                </div>
                            </div>
                            <label class="jc-check"><input type="checkbox" id="ptConfirmed" class="form-check-input">
                                <span><strong id="ptConfirmText">I checked this payment in the GCash / bank account.</strong><br><span class="jc-help">The package starts right away and counts as completed revenue.</span></span></label>
                        </section>
                    </div>

                    <!-- The receipt -->
                    <aside class="pt-sum" aria-label="Summary" aria-live="polite">
                        <div class="pt-sum-head"><small>Summary</small><b id="ptSumMember">No member chosen</b><span id="ptSumCode"></span></div>
                        <div class="pt-sum-body">
                            <div class="pt-sum-row"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><div><b id="ptSumPkg" class="is-empty">Choose a package</b><small id="ptSumPkgSub"></small></div></div>
                            <div class="pt-sum-row"><i class="fa-solid fa-user-tie" aria-hidden="true"></i><div><b id="ptSumTrainer" class="is-empty">Choose a trainer</b><small id="ptSumTrainerSub"></small></div></div>
                            <table class="pt-bill"><tbody id="ptSumBill"></tbody></table>
                            <span class="pt-save" id="ptSumSave" hidden><i class="fa-solid fa-tag" aria-hidden="true"></i><span></span></span>
                        </div>
                        <div class="pt-sum-foot" id="ptSumFoot">Paid now — the package starts today.</div>
                    </aside>
                </div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="ptSubmit"><i class="fa-solid fa-receipt" aria-hidden="true"></i><span id="ptSubmitText">Record sale</span></button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var st = window._jcPt = window._jcPt || {};
    var CARD = ['Credit Card', 'Debit Card'];
    st.csrf = <?= json_encode(csrf_token()) ?>;
    st.url = 'pt_packages_ajax.php';
    st.today = <?= json_encode(date('Y-m-d')) ?>;
    function $(id) { return document.getElementById(id); }
    function money(n) { return jcFormat.money(Number(n) || 0); }
    function plural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }
    function initials(name) { var w = String(name || '').trim().split(/\s+/); return ((w[0] || '?').charAt(0) + (w.length > 1 ? w[w.length - 1].charAt(0) : '')).toUpperCase(); }
    function err(msg) { var e = $('ptErr'); if (!e) return; $('ptErrText').textContent = msg || ''; e.hidden = !msg; if (msg) e.scrollIntoView({ block: 'nearest' }); }
    function req(url, opt) {
        return fetch(url, Object.assign({ credentials: 'same-origin' }, opt || {})).then(function (r) {
            if (r.status === 401 || r.redirected) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); throw new Error('expired'); }
            return r.json();
        });
    }
    function packages() { return (st.data && st.data.packages) || []; }
    function trainers() { return (st.data && st.data.trainers) || []; }
    function trainerById(id) { return trainers().find(function (x) { return x.id === id; }) || null; }
    function pkgById(id) { return packages().find(function (p) { return p.package_id === id; }) || null; }

    // What is being sold — the same rule as includes/pt_packages.php jcPtQuote (the server prices it again)
    st.quote = function () {
        var list = packages();
        if (st.mode === 'custom') {
            var n = parseInt($('ptCustom').value, 10);
            if (!n || n < 1 || n > (st.data ? st.data.maxCustom : 200) || !list.length) return null;
            var rate = null;
            list.forEach(function (p) { if (p.sessions <= n && (!rate || p.sessions > rate.sessions || (p.sessions === rate.sessions && p.per_session < rate.per_session))) rate = p; });
            if (!rate) list.forEach(function (p) { if (!rate || p.sessions < rate.sessions) rate = p; });
            var price = Math.round(n * rate.price / rate.sessions);
            return { name: plural(n, 'session') + ' (custom)', sessions: n, price: price, per: Math.round(price / n * 100) / 100, months: 1, custom: true, rateFrom: rate.name, ratePer: rate.price / rate.sessions, validity: rate.validity_days };
        }
        var p = pkgById(st.pkgId); if (!p) return null;
        var m = Math.max(1, Math.min(st.data ? st.data.maxMonths : 12, st.months || 1));
        return { name: m > 1 ? p.name + ' × ' + m + ' months' : p.name, sessions: p.sessions * m, price: Math.round(p.price * m * 100) / 100, per: p.per_session,
                 months: m, custom: false, base: p, validity: p.validity_days ? p.validity_days * m : null };
    };

    st.syncMethod = function () {
        var m = st.method, card = CARD.indexOf(m) > -1;
        document.querySelectorAll('#ptMethods [data-pt-method]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-pt-method') === m ? 'true' : 'false'); });
        $('ptRefLabel').textContent = card ? 'Approval code' : 'Reference number';
        $('ptRef').placeholder = card ? 'Code on the terminal slip' : 'e.g. 1009 223 4471';
        $('ptProofReq').hidden = card;
        $('ptProofHelp').textContent = card ? 'Optional for cards — a photo of the slip.' : 'Required for ' + m + '. Screenshot or PDF, up to 5 MB.';
        $('ptConfirmText').textContent = card ? 'I checked this payment on the card terminal.' : 'I checked this payment in the GCash / bank account.';
        st.syncSteps();
    };

    // the bill: package + discount / extra charge → total due (what the member pays now)
    st.syncBill = function () {
        var q = st.quote();
        st.adj.set({ lines: q ? [{ label: q.name, sub: plural(q.sessions, 'session') + ' of personal training', amount: q.price }] : [], paid: null });
        st.renderSummary();
    };
    st.renderSummary = function () {
        var q = st.quote(), s = st.adj ? st.adj.get() : null, m = st.member, t = trainerById(st.trainerId);
        $('ptSumMember').textContent = m ? m.name : 'No member chosen';
        $('ptSumCode').textContent = m ? [m.code, m.plan].filter(Boolean).join(' · ') : '';
        var pk = $('ptSumPkg'), pks = $('ptSumPkgSub');
        pk.classList.toggle('is-empty', !q);
        pk.textContent = q ? q.name : (st.mode === 'custom' ? 'Enter the number of sessions' : 'Choose a package');
        pks.textContent = q ? plural(q.sessions, 'session') + ' · ' + (q.custom ? 'at the ' + q.rateFrom + ' rate' : money(q.per) + ' a session') + (q.validity ? ' · use within ' + q.validity + ' days' : '') : '';
        var tr = $('ptSumTrainer');
        tr.classList.toggle('is-empty', !t);
        tr.textContent = t ? t.name : 'Choose a trainer';
        $('ptSumTrainerSub').textContent = t && t.spec ? t.spec : '';
        var rows = '';
        if (q) {
            rows += '<tr><td>Price<small>' + jcEsc(q.custom ? plural(q.sessions, 'session') + ' × ' + money(q.ratePer) + ' (' + q.rateFrom + ' rate)'
                                                          : (q.months > 1 ? money(q.base.price) + ' × ' + q.months + ' months' : plural(q.sessions, 'session'))) + '</small></td><td>' + jcEsc(money(q.price)) + '</td></tr>';
            if (s && s.adj && !s.error) {
                // a listed discount reads "Senior citizen (20%)"; an Other one "Discount (8.6%)" + its reason
                var lbl = s.adj < 0 ? s.label : 'Extra charge', sub = s.adj < 0 && s.discountId ? 'Discount' : s.reason;
                rows += '<tr class="' + (s.adj < 0 ? 'is-minus' : 'is-plus') + '"><td>' + jcEsc(lbl) + (sub ? '<small>' + jcEsc(sub) + '</small>' : '') + '</td>'
                      + '<td>' + (s.adj < 0 ? '−' : '+') + jcEsc(money(Math.abs(s.adj))) + '</td></tr>';
            }
            rows += '<tr class="is-total"><td>Total due</td><td>' + jcEsc(money(s && s.expected !== null && !s.error ? s.expected : q.price)) + '</td></tr>';
        } else {
            rows = '<tr><td class="jc-text-muted">The price shows once a package is chosen.</td><td></td></tr>';
        }
        $('ptSumBill').innerHTML = rows;
        var save = $('ptSumSave'), saved = q && s && s.adj < 0 && !s.error ? Math.abs(s.adj) : 0;
        save.hidden = !saved;
        if (saved) save.querySelector('span').textContent = 'Saves ' + money(saved) + (s.percent ? ' (' + (Math.round(s.percent * 100) / 100) + '%)' : '');
        $('ptSubmitText').textContent = q && s && s.expected !== null && !s.error ? 'Record sale · ' + money(s.expected) : 'Record sale';
        st.syncSteps();
    };
    // the step numbers turn into ticks as each part is done
    st.syncSteps = function () {
        var s = st.adj ? st.adj.get() : null, card = CARD.indexOf(st.method) > -1;
        var done = {
            member: !!st.member,
            package: !!st.quote(),
            trainer: !!st.trainerId,
            discount: !!(s && !s.error && !s.needsReason),
            payment: !!($('ptRef').value.trim() && (card || $('ptProof').files.length) && $('ptConfirmed').checked)
        };
        document.querySelectorAll('#ptSaleModal [data-pt-step]').forEach(function (el) { el.classList.toggle('is-done', !!done[el.getAttribute('data-pt-step')]); });
    };

    st.setMode = function (mode) {
        st.mode = mode === 'custom' ? 'custom' : 'package';
        document.querySelectorAll('#ptSaleModal [data-pt-mode]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-pt-mode') === st.mode ? 'true' : 'false'); });
        document.querySelectorAll('#ptSaleModal [data-pt-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-pt-panel') !== st.mode; });
        st.syncQty(); st.syncBill();
    };
    st.setMonths = function (n) {
        var max = st.data ? st.data.maxMonths : 12;
        st.months = Math.max(1, Math.min(max, parseInt(n, 10) || 1));
        $('ptMonths').value = st.months;
        st.syncQty(); st.syncBill();
    };
    st.syncQty = function () {
        var p = pkgById(st.pkgId), m = st.months || 1;
        $('ptMonthsBox').hidden = !p;
        document.querySelectorAll('#ptMonthChips [data-pt-months]').forEach(function (b) { b.setAttribute('aria-pressed', +b.getAttribute('data-pt-months') === m ? 'true' : 'false'); });
        document.querySelector('#ptSaleModal [data-pt-step-m="-1"]').disabled = m <= 1;
        document.querySelector('#ptSaleModal [data-pt-step-m="1"]').disabled = m >= (st.data ? st.data.maxMonths : 12);
        if (p) $('ptMonthsSum').innerHTML = m > 1
            ? jcEsc(p.name) + ' × ' + m + ' months = <b>' + jcEsc(plural(p.sessions * m, 'session')) + '</b> · ' + jcEsc(money(p.price)) + ' × ' + m + ' = <b>' + jcEsc(money(p.price * m)) + '</b>'
            : '<b>' + jcEsc(plural(p.sessions, 'session')) + '</b> for ' + jcEsc(money(p.price)) + '. More months multiply the sessions and the price.';
        var c = parseInt($('ptCustom').value, 10) || 0, q = st.mode === 'custom' ? st.quote() : null;
        document.querySelectorAll('#ptCustomChips [data-pt-custom]').forEach(function (b) { b.setAttribute('aria-pressed', +b.getAttribute('data-pt-custom') === c ? 'true' : 'false'); });
        document.querySelector('#ptSaleModal [data-pt-step-c="-1"]').disabled = c <= 1;
        $('ptCustomSum').innerHTML = q ? '<b>' + jcEsc(plural(q.sessions, 'session')) + '</b> × ' + jcEsc(money(q.ratePer)) + ' (the ' + jcEsc(q.rateFrom) + ' rate) = <b>' + jcEsc(money(q.price)) + '</b>'
                                       : 'Priced at the per-session rate of the biggest package that fits.';
    };

    st.renderPkgs = function () {
        var list = packages();
        $('ptPkgs').innerHTML = list.length ? list.map(function (p) {
            return '<button type="button" class="pt-pkg" data-pt-pkg="' + p.package_id + '" aria-pressed="' + (p.package_id === st.pkgId) + '">'
                + '<span class="pt-pkg-n">' + p.sessions + '<small>' + (p.sessions === 1 ? 'session' : 'sessions') + '</small></span>'
                + '<span class="pt-pkg-price">' + jcEsc(money(p.price)) + '</span>'
                + '<span class="pt-pkg-sub">' + (p.sessions > 1 ? jcEsc(money(p.per_session)) + ' a session' : 'Single session') + '</span>'
                + (p.validity_days ? '<span class="pt-pkg-sub">Use within ' + p.validity_days + ' days</span>' : '')
                + (p.save > 0 ? '<span class="pt-pkg-save">Save ' + jcEsc(money(p.save)) + '</span>' : '')
                + '</button>';
        }).join('') : '<p class="jc-help">No PT packages are on sale. The Project Manager adds them in Settings › Payment plans.</p>';
        st.syncQty();
    };
    st.renderTrainers = function () {
        var list = trainers(), q = ($('ptTrainerSearch').value || '').trim().toLowerCase(), m = st.member;
        var cur = m ? ((m.pt && m.pt.trainerId) || m.trainerId || null) : null;
        $('ptTrainerSearch').hidden = list.length <= 6;
        var shown = list.filter(function (t) { return !q || (t.name + ' ' + (t.spec || '')).toLowerCase().indexOf(q) > -1; });
        // the member's own trainer first, then by name (the server's order)
        shown.sort(function (a, b) { return (b.id === cur) - (a.id === cur); });
        $('ptTrainers').innerHTML = list.length ? (shown.length ? shown.map(function (t) {
            var av = t.photo ? '<img src="' + jcEsc(t.photo) + '" alt="" data-initials="' + jcEsc(initials(t.name)) + '" onerror="jcAvatarFallback(this)">' : jcEsc(initials(t.name));
            var sub = [t.spec, t.years ? t.years + ' yr' + (t.years === 1 ? '' : 's') + ' experience' : ''].filter(Boolean).join(' · ');
            return '<button type="button" class="pt-trainer" data-pt-trainer="' + t.id + '" aria-pressed="' + (t.id === st.trainerId) + '">'
                + '<span class="jc-avatar" aria-hidden="true">' + av + '</span>'
                + '<span class="pt-trainer-text"><span class="pt-trainer-name">' + jcEsc(t.name) + '</span>'
                + (sub ? '<span class="pt-trainer-sub">' + jcEsc(sub) + '</span>' : '')
                + '<span class="pt-trainer-tags">'
                +   (t.id === cur ? '<span class="pt-tag is-current">Current trainer</span>' : '')
                +   (t.leave ? '<span class="pt-tag is-leave">On leave today</span>' : '')
                +   '<span class="pt-tag">' + plural(t.clients, 'client') + '</span>'
                + '</span></span></button>';
        }).join('') : '<p class="jc-help">No trainer matches “' + jcEsc(q) + '”.</p>') : '<p class="jc-help">No active trainers in this branch.</p>';
        st.syncTrainer();
    };
    st.syncTrainer = function () {
        var m = st.member, tid = st.trainerId, help = $('ptTrainerHelp'), warn = false, txt = 'The trainer books every session with the member.';
        if (m && m.pt && m.pt.trainerId && tid && m.pt.trainerId !== tid && m.pt.left > 0) {
            txt = m.name.split(' ')[0] + ' moves from ' + m.pt.trainer + ' to ' + (trainerById(tid) || {}).name + ' — their ' + plural(m.pt.left, 'session') + ' left go with them, and upcoming sessions with ' + m.pt.trainer + ' are cancelled.';
            warn = true;
        } else if (m && m.trainerId && tid && m.trainerId !== tid) {
            txt = 'This becomes ' + m.name.split(' ')[0] + '\'s trainer (now ' + ((trainerById(m.trainerId) || {}).name || 'another trainer') + '). Upcoming sessions with the old trainer are cancelled.';
            warn = true;
        } else if (tid && (trainerById(tid) || {}).leave) {
            txt = (trainerById(tid) || {}).name + ' is on leave today — sessions can be booked for when they\'re back.';
            warn = true;
        }
        help.textContent = txt;
        help.classList.toggle('is-warn', warn);
        st.renderSummary();
    };
    st.setMember = function (m) {
        st.member = m;
        $('ptWho').hidden = !!m; $('ptMember').hidden = !m; $('ptResults').hidden = true;
        var now = $('ptNow');
        if (!m) { now.hidden = true; $('ptWhoInput').value = ''; st.trainerId = null; st.renderTrainers(); return; }
        $('ptMemberAvatar').textContent = initials(m.name);
        $('ptMemberName').textContent = m.name;
        $('ptMemberMeta').textContent = [m.code, m.plan, m.until ? 'until ' + jcFormat.date(m.until) : ''].filter(Boolean).join(' · ');
        now.hidden = false; now.className = 'pt-now'; now.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i><span>Loading their PT…</span>';
        if (!st.trainerId && m.trainerId) st.trainerId = m.trainerId;
        st.renderTrainers();
        req(st.url + '?ajax=member&id=' + m.id).then(function (res) {
            if (!res.success || st.member !== m) return;
            m.pt = res.pt;
            var t = [];
            if (res.pt.left > 0) t.push(plural(res.pt.left, 'PT session') + ' left' + (res.pt.trainer ? ' with ' + res.pt.trainer : '') + (res.pt.booked ? ' (' + res.pt.booked + ' booked)' : '') + ' — this sale adds to them.');
            else t.push('No PT sessions left.');
            var warn = res.pt.pending.length > 0;
            if (warn) t.push('A package bought online is waiting for verification (receipt ' + res.pt.pending[0].receipt + ') — verify it on Payments instead.');
            now.className = 'pt-now' + (warn ? ' is-warn' : '');
            now.innerHTML = '<i class="fa-solid ' + (warn ? 'fa-triangle-exclamation' : 'fa-circle-info') + '" aria-hidden="true"></i><span>' + jcEsc(t.join(' ')) + '</span>';
            if (res.pt.trainerId) st.trainerId = res.pt.trainerId;
            st.renderTrainers();
        }).catch(function () { now.hidden = true; });
    };
    st.search = function () {
        var q = $('ptWhoInput').value.trim().toLowerCase(), box = $('ptResults');
        if (!q) { box.hidden = true; return; }
        var hits = ((st.data && st.data.members) || []).filter(function (m) { return (m.name + ' ' + m.code).toLowerCase().indexOf(q) > -1; }).slice(0, 8);
        box.innerHTML = hits.length ? hits.map(function (m, i) {
            return '<button type="button" class="pt-result' + (i === 0 ? ' is-active' : '') + '" role="option" data-pt-member="' + m.id + '"><span>' + jcEsc(m.name) + '</span><small>' + jcEsc(m.code + (m.plan ? ' · ' + m.plan : '')) + '</small></button>';
        }).join('') : '<p class="jc-help" style="padding:8px 12px;margin:0">No active member matches. Only members with an active membership can buy PT.</p>';
        box.hidden = false;
    };
    st.submit = function (btn) {
        var m = st.member, q = st.quote(), meth = st.method, ref = $('ptRef').value.trim(), file = $('ptProof').files[0];
        var s = st.adj.get();
        if (!m) { err('Choose the member.'); $('ptWhoInput').focus(); return; }
        if (!q) { err(st.mode === 'custom' ? 'Enter how many sessions.' : 'Choose a package.'); (st.mode === 'custom' ? $('ptCustom') : $('ptPkgs')).scrollIntoView({ block: 'nearest' }); return; }
        if (!st.trainerId) { err('Choose the trainer.'); $('ptTrainers').scrollIntoView({ block: 'nearest' }); return; }
        if (s.error) { err(s.error); st.adj.focus(); return; }
        if (s.needsReason) { err('Enter the reason for the ' + (s.kind === 'discount' ? 'discount' : 'extra charge') + '.'); st.adj.focus(); return; }
        if (!ref) { err(CARD.indexOf(meth) > -1 ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.'); $('ptRef').focus(); return; }
        if (CARD.indexOf(meth) < 0 && !file) { err('Attach the proof of payment for ' + meth + '.'); $('ptProof').focus(); return; }
        if (!$('ptConfirmed').checked) { err('Tick "' + $('ptConfirmText').textContent + '" first.'); $('ptConfirmed').focus(); return; }
        err('');
        var fd = new FormData();
        fd.append('action', 'sell'); fd.append('csrf_token', st.csrf);
        fd.append('member_id', m.id); fd.append('trainer_id', st.trainerId);
        if (q.custom) fd.append('custom_sessions', q.sessions);
        else { fd.append('package_id', q.base.package_id); fd.append('months', q.months); }
        fd.append('payment_method', meth); fd.append('reference_number', ref); fd.append('payment_date', $('ptDate').value || st.today);
        fd.append('notes', $('ptNotes').value.trim()); fd.append('payment_confirmed', '1');
        st.adj.append(fd);   // the discount: discount_id / discount_percent / adjustment_amount + reason
        if (file) fd.append('proof', file);
        jcBtnLoading(btn, true);
        req(st.url, { method: 'POST', body: fd }).then(function (res) {
            jcBtnLoading(btn, false);
            if (!res.success) { err(res.message || 'Could not record the sale.'); return; }
            var el = $('ptSaleModal'); el._jcSubmitted = true;
            var done = st.onDone; st.onDone = null;
            bootstrap.Modal.getOrCreateInstance(el).hide();
            jcToast(res.message || 'PT package sold.', 'success');
            if (done) done(res);
        }).catch(function (e) { jcBtnLoading(btn, false); if (e.message !== 'expired') err('Network error. Please try again.'); });
    };

    window.jcPtSaleOpen = function (opts) {
        opts = opts || {};
        var el = $('ptSaleModal'); if (!el) return;
        if (!window.jcAdjust || window.jcAdjust.v < 3) { jcToast('Please reload the page (Ctrl+F5) to sell PT packages.', 'error'); return; }
        st.onDone = opts.onDone || null; st.member = null; st.pkgId = null; st.months = 1; st.trainerId = null; st.data = null; st.method = <?= json_encode(JC_STAFF_PAYMENT_METHODS[0]) ?>;
        ['ptRef', 'ptNotes', 'ptWhoInput', 'ptCustom', 'ptTrainerSearch'].forEach(function (id) { $(id).value = ''; });
        $('ptProof').value = ''; $('ptConfirmed').checked = false; $('ptDate').value = st.today; $('ptMonths').value = 1;
        err('');
        st.adj = jcAdjust.bind($('ptAdj'), { lines: [], paid: null, capPct: null, for: 'pt', onChange: function () { if (st.data) st.renderSummary(); } });
        st.adj.reset();
        $('ptPkgs').innerHTML = '<p class="jc-help">Loading packages…</p>';
        $('ptTrainers').innerHTML = '';
        st.mode = 'package';
        document.querySelectorAll('#ptSaleModal [data-pt-mode]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-pt-mode') === 'package' ? 'true' : 'false'); });
        document.querySelectorAll('#ptSaleModal [data-pt-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-pt-panel') !== 'package'; });
        st.syncMethod();
        $('ptWho').hidden = false; $('ptMember').hidden = true; $('ptNow').hidden = true;
        bootstrap.Modal.getOrCreateInstance(el).show();
        req(st.url + '?ajax=open' + (opts.memberId ? '&member_id=' + encodeURIComponent(opts.memberId) : '')).then(function (res) {
            if (!res.success) { err(res.message || 'Could not load the packages.'); return; }
            st.data = res;
            $('ptMonths').max = res.maxMonths; $('ptCustom').max = res.maxCustom;
            st.adj.set({ capPct: res.capPct });
            st.renderPkgs(); st.syncBill();
            if (res.member) {
                if (res.member.status !== 'Active') err(res.member.name + '\'s membership isn\'t active, so they can\'t buy PT yet. Renew the membership first.');
                st.setMember(res.member);
            } else { st.renderTrainers(); setTimeout(function () { $('ptWhoInput').focus(); }, 250); }
        }).catch(function (e) { if (e.message !== 'expired') err('Could not load the packages. Check your connection.'); });
    };

    if (!window._jcPtBound) {
        window._jcPtBound = true;
        document.addEventListener('input', function (e) {
            var s = window._jcPt; if (!s || !e.target.closest || !e.target.closest('#ptSaleModal')) return;
            if (e.target.id === 'ptWhoInput') s.search();
            else if (e.target.id === 'ptMonths') { if (e.target.value !== '') s.setMonths(e.target.value); }
            else if (e.target.id === 'ptCustom') { s.syncQty(); s.syncBill(); }
            else if (e.target.id === 'ptTrainerSearch') s.renderTrainers();
            else if (e.target.id === 'ptRef') s.syncSteps();
        });
        document.addEventListener('keydown', function (e) {
            if (e.target.id !== 'ptWhoInput') return;
            var box = document.getElementById('ptResults'), items = Array.prototype.slice.call(box.querySelectorAll('[data-pt-member]'));
            if (!items.length || box.hidden) return;
            var i = items.findIndex(function (b) { return b.classList.contains('is-active'); });
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault(); items.forEach(function (b) { b.classList.remove('is-active'); });
                i = (i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; items[i].classList.add('is-active'); items[i].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') { e.preventDefault(); (items[i] || items[0]).click(); }
        });
        document.addEventListener('change', function (e) {
            var s = window._jcPt; if (!s || !e.target.closest || !e.target.closest('#ptSaleModal')) return;
            if (e.target.id === 'ptMonths') s.setMonths(e.target.value);
            if (e.target.id === 'ptProof' || e.target.id === 'ptConfirmed') s.syncSteps();
        });
        document.addEventListener('click', function (e) {
            var s = window._jcPt; if (!s || !e.target.closest || !e.target.closest('#ptSaleModal')) return;
            var b = e.target.closest('[data-pt-member]');
            if (b) { var id = +b.getAttribute('data-pt-member'); s.setMember((s.data.members || []).find(function (m) { return m.id === id; }) || null); return; }
            if ((b = e.target.closest('[data-pt-mode]'))) { s.setMode(b.getAttribute('data-pt-mode')); if (s.mode === 'custom') document.getElementById('ptCustom').focus(); return; }
            if ((b = e.target.closest('[data-pt-pkg]'))) { s.pkgId = +b.getAttribute('data-pt-pkg'); s.renderPkgs(); s.syncBill(); return; }
            if ((b = e.target.closest('[data-pt-months]'))) { s.setMonths(b.getAttribute('data-pt-months')); return; }
            if ((b = e.target.closest('[data-pt-step-m]'))) { s.setMonths((s.months || 1) + parseInt(b.getAttribute('data-pt-step-m'), 10)); return; }
            if ((b = e.target.closest('[data-pt-custom]'))) { document.getElementById('ptCustom').value = b.getAttribute('data-pt-custom'); s.syncQty(); s.syncBill(); return; }
            if ((b = e.target.closest('[data-pt-step-c]'))) {
                var inp = document.getElementById('ptCustom'), max = s.data ? s.data.maxCustom : 200;
                inp.value = Math.max(1, Math.min(max, (parseInt(inp.value, 10) || 0) + parseInt(b.getAttribute('data-pt-step-c'), 10)));
                s.syncQty(); s.syncBill(); return;
            }
            if ((b = e.target.closest('[data-pt-trainer]'))) { s.trainerId = +b.getAttribute('data-pt-trainer'); s.renderTrainers(); return; }
            if ((b = e.target.closest('[data-pt-method]'))) { s.method = b.getAttribute('data-pt-method'); s.syncMethod(); return; }
            if (e.target.closest('#ptChange')) { s.setMember(null); setTimeout(function () { document.getElementById('ptWhoInput').focus(); }, 50); return; }
            b = e.target.closest('#ptSubmit'); if (b) s.submit(b);
        });
    }
})();
</script>
