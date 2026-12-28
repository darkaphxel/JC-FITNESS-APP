<?php
// ============================================================
// JC Fitness — Shared HTML email templates
// One branded shell (logo + accent bar + footer) plus a small
// category-badge system, used by every system email so welcome /
// payment-reminder / expiry / announcement mails all read
// as one consistent design instead of each caller improvising.
// ============================================================

// Outer chrome: logo header, red accent bar, content slot, footer.
// The logo is embedded (cid:jcflogo) by sendEmail() in mailer.php —
// a remote <img src="http://localhost/..."> would never load for a
// recipient opening the email on their own device.
function renderEmailShell($innerHtml) {
    return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ececec;padding:36px 0;font-family:'Segoe UI',Arial,sans-serif;">
  <tr><td align="center">
    <table role="presentation" width="480" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 18px rgba(0,0,0,0.10);">
      <tr>
        <td align="center" style="padding:34px 32px 24px;background:#fff6f6;">
          <img src="cid:jcflogo" alt="JC Fitness" width="200" style="display:block;max-width:200px;height:auto;border:0;">
        </td>
      </tr>
      <tr><td style="height:4px;background:#e11d2e;line-height:4px;font-size:0;">&nbsp;</td></tr>
      <tr>
        <td style="padding:34px 32px;">
{$innerHtml}
        </td>
      </tr>
      <tr>
        <td style="padding:20px 32px;background:#fafafa;border-top:1px solid #eeeeee;" align="center">
          <p style="margin:0 0 4px;color:#777777;font-size:12px;font-weight:600;">JC Fitness &mdash; Powered by Xtreme Gym Equipment</p>
          <p style="margin:0;color:#aaaaaa;font-size:11px;">Questions? Just reply to this email and we'll help you out.</p>
        </td>
      </tr>
    </table>
  </td></tr>
</table>
HTML;
}

// Small uppercase pill used at the top of every email to signal its category.
// $color: 'dark' (neutral/FYI), 'amber' (heads up), 'red' (needs action now).
function renderBadge($label, $color = 'dark') {
    $bg = ['red' => '#e11d2e', 'amber' => '#f59f00', 'dark' => '#0d0d0d'][$color] ?? '#0d0d0d';
    $label = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    return "<span style=\"display:inline-block;background:{$bg};color:#ffffff;font-size:11px;font-weight:800;letter-spacing:.6px;padding:5px 13px;border-radius:14px;\">{$label}</span>";
}

function renderCtaButton($label, $url, $center = false) {
    $label     = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    $url       = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    $alignAttr = $center ? ' align="center"' : '';
    return <<<HTML
          <table role="presentation" cellpadding="0" cellspacing="0"{$alignAttr}>
            <tr>
              <td style="background:#e11d2e;border-radius:30px;box-shadow:0 3px 10px rgba(225,29,46,0.35);">
                <a href="{$url}" style="display:inline-block;padding:12px 30px;color:#ffffff;font-size:14px;font-weight:700;text-decoration:none;border-radius:30px;">{$label} &rarr;</a>
              </td>
            </tr>
          </table>
HTML;
}

// Account-creation email (member / trainer / branch admin) with temp credentials.
function renderWelcomeEmail($firstName, $roleLabel, $email, $tempPassword, $loginUrl = null, $extraInfoHtml = '') {
    $loginUrl     = $loginUrl ?: (APP_URL . '/login.php');
    $greeting     = $firstName ? ('Welcome, ' . htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') . '!') : 'Welcome to JC Fitness!';
    $roleLabel    = htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8');
    $emailSafe    = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $tempPassword = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');
    $badge        = renderBadge('🎉 ACCOUNT CREATED', 'dark');
    $ctaHtml      = renderCtaButton('Log In Now', $loginUrl);

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">{$greeting}</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            An account has been created for you on the JC Fitness system as a <strong>{$roleLabel}</strong>.
          </p>
          {$extraInfoHtml}
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:20px 0;">
            <tr>
              <td style="padding:18px 20px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Email</div>
                <div style="font-size:14.5px;color:#0d0d0d;margin-bottom:16px;">{$emailSafe}</div>
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Temporary Password</div>
                <div style="font-size:15px;color:#0d0d0d;font-family:Consolas,Menlo,monospace;background:#ffffff;border:1px dashed #e0b7ba;border-radius:5px;padding:7px 11px;display:inline-block;">{$tempPassword}</div>
              </td>
            </tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            For your security, please log in and change this password as soon as possible.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Account-setup email (member / trainer / branch admin) — no password exists
// yet; the recipient creates their own via the link, reusing the same
// reset-token flow as forgot_password.php/reset_password.php. Preferred over
// renderWelcomeEmail()'s temp-password box for any account a staff member
// creates on someone else's behalf.
function renderAccountSetupEmail($firstName, $roleLabel, $email, $setupUrl, $extraInfoHtml = '') {
    $greeting  = $firstName ? ('Welcome, ' . htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') . '!') : 'Welcome to JC Fitness!';
    $roleLabel = htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8');
    $emailSafe = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $badge     = renderBadge('🎉 ACCOUNT CREATED', 'dark');
    $ctaHtml   = renderCtaButton('Set Your Password', $setupUrl);

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">{$greeting}</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            An account has been created for you on the JC Fitness system as a <strong>{$roleLabel}</strong>.
          </p>
          {$extraInfoHtml}
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:20px 0;">
            <tr>
              <td style="padding:18px 20px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Email</div>
                <div style="font-size:14.5px;color:#0d0d0d;">{$emailSafe}</div>
              </td>
            </tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            Click below to create your password and log in. This link expires in 72 hours.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Payment-due reminder ($type: '1_week' | '3_days' | '1_day' | 'overdue').
function renderPaymentReminderEmail($firstName, $amount, $planName, $dueLabel, $type) {
    $firstName = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');
    $planName  = htmlspecialchars($planName, ENT_QUOTES, 'UTF-8');
    $dueLabel  = htmlspecialchars($dueLabel, ENT_QUOTES, 'UTF-8');

    switch ($type) {
        case '1_week':
            $headline = 'Payment Due in 7 Days';
            $timing   = "is due on <strong>{$dueLabel}</strong>";
            $badge    = renderBadge('💳 PAYMENT REMINDER', 'dark');
            break;
        case '3_days':
            $headline = 'Payment Due in 3 Days';
            $timing   = "is due on <strong>{$dueLabel}</strong>";
            $badge    = renderBadge('💳 PAYMENT REMINDER', 'amber');
            break;
        case '1_day':
            $headline = 'Payment Due Tomorrow';
            $timing   = "is due <strong>tomorrow ({$dueLabel})</strong>";
            $badge    = renderBadge('💳 PAYMENT REMINDER', 'amber');
            break;
        default: // overdue
            $headline = 'Payment Overdue';
            $timing   = "was due on <strong>{$dueLabel}</strong> and is now overdue";
            $badge    = renderBadge('💳 PAYMENT OVERDUE', 'red');
            break;
    }

    $ctaHtml = renderCtaButton('Pay Now', APP_URL . '/member/payments.php');

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">{$headline}</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$firstName}, your payment of <strong>&#8369;{$amount}</strong> for <strong>{$planName}</strong> {$timing}.
          </p>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            Please settle your payment to continue enjoying our services without interruption.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Membership countdown notice: the reminders in the last week, the daily
// grace-period countdown and the "account locked" notice.
// cron/membership_expiry_notices.php picks the step and writes the copy. $n:
//   badge  [label, 'amber' | 'red']    headline, intro, note: plain text
//   count  [figure, caption] or null   the big countdown number
//   bar    [filled, total] or null     grace days left, as segments
//   rows   [label => value]            the details box
//   url    where "Renew Now" goes
function renderMembershipExpiryEmail($firstName, array $n) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    // Stored names went through sanitize() — decode first so "&#039;" isn't escaped twice
    $first = $e(html_entity_decode($firstName ?: 'there', ENT_QUOTES, 'UTF-8'));
    $badge = renderBadge($n['badge'][0], $n['badge'][1]);
    [$accent, $soft, $line] = $n['badge'][1] === 'amber'
        ? ['#f59f00', '#fff8eb', '#f3dfb4']
        : ['#e11d2e', '#fff6f6', '#f1d9db'];

    $countHtml = '';
    if (!empty($n['count'])) {
        $barHtml = '';
        if (!empty($n['bar'])) {
            [$filled, $total] = $n['bar'];
            $cells = '';
            for ($i = 1; $i <= $total; $i++) {
                $bg = $i <= $filled ? $accent : '#e6d3d5';
                $cells .= "<td style=\"height:6px;line-height:6px;font-size:0;background:{$bg};border-radius:3px;\">&nbsp;</td>";
                if ($i < $total) $cells .= '<td width="6" style="width:6px;line-height:6px;font-size:0;">&nbsp;</td>';
            }
            $barHtml = "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"margin-top:16px;\"><tr>{$cells}</tr></table>";
        }
        $countHtml = <<<HTML
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:{$soft};border:1px solid {$line};border-radius:10px;margin:0 0 20px;">
            <tr>
              <td align="center" style="padding:22px 24px 20px;">
                <div style="font-size:52px;line-height:1;font-weight:800;color:{$accent};">{$e($n['count'][0])}</div>
                <div style="margin-top:8px;font-size:12px;font-weight:700;letter-spacing:.8px;text-transform:uppercase;color:#777777;">{$e($n['count'][1])}</div>
                {$barHtml}
              </td>
            </tr>
          </table>
HTML;
    }

    $rowsHtml = '';
    foreach ($n['rows'] as $label => $value) {
        $rowsHtml .= "<tr><td style=\"padding:4px 0;color:#999999;font-size:12.5px;vertical-align:top;\">{$e($label)}</td>"
                   . "<td style=\"padding:4px 0 4px 12px;color:#0d0d0d;font-size:12.5px;text-align:right;\">{$e($value)}</td></tr>";
    }
    $ctaHtml = renderCtaButton('Renew Now', $n['url']);

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">{$e($n['headline'])}</h2>
          <p style="margin:0 0 20px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$first}, {$e($n['intro'])}
          </p>
{$countHtml}
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$rowsHtml}</table></td></tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">{$e($n['note'])}</p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Announcement email (PM Communications) — its own "branded card" layout:
// dark header with the white-lettered logo (cid:jcflogodark, embedded by
// mailer.php when referenced), red accent line, priority label + date, big
// title, greeting, message, full-width photo, "Open JC Fitness" button and a
// footer with the gym's contact details from Settings.
// $bodyHtml is already escaped + nl2br'd by the caller. $opts: date (label),
// preheader (plain text), ctaUrl, logoSrc (a real URL for in-page previews,
// where cid: images can't load), imageW/imageH (photo size in px, for sizing).
function renderAnnouncementEmail($firstName, $title, $bodyHtml, $priority = 'Normal', $imageUrl = null, array $opts = []) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $firstName = $e($firstName ?: 'there');
    $title     = $e($title);
    $date      = $e(strtoupper($opts['date'] ?? date('M j, Y')));
    $ctaUrl    = $e($opts['ctaUrl'] ?? (APP_URL . '/login.php'));
    $preheader = $e(mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($opts['preheader'] ?? ''))), 0, 110));
    $logoSrc   = !empty($opts['logoSrc']) ? $e($opts['logoSrc']) : 'cid:jcflogodark';

    [$label, $pillBg, $pillFg] = [
        'Urgent'    => ['URGENT', '#e11d2e', '#ffffff'],
        'Important' => ['IMPORTANT', '#f59f00', '#1a1a1a'],
    ][$priority] ?? ['ANNOUNCEMENT', '#0d0d0d', '#ffffff'];

    $s = function ($k, $d) { return function_exists('getSetting') ? (string)getSetting($k, $d) : $d; };
    $company = $e($s('company_name', 'JC Fitness'));
    $contact = array_filter([$e($s('company_address', '')), $e($s('company_phone', '')), $e($s('company_email', ''))]);
    $contactHtml = $contact ? '<p style="margin:6px 0 0;font-size:12px;line-height:1.6;color:#9a9a9a;">' . implode(' &nbsp;&middot;&nbsp; ', $contact) . '</p>' : '';

    // Tall photos/posters would fill the whole email at 520px wide: cap the shown
    // height at ~460px by narrowing them (centred, never cropped). Gmail ignores
    // object-fit, so the width is worked out here from the real image size.
    $imageRow = '';
    if (!empty($imageUrl)) {
        $w = (int)($opts['imageW'] ?? 0); $h = (int)($opts['imageH'] ?? 0);
        $show = ($w > 0 && $h > 0) ? max(220, min(520, (int)round(460 * $w / $h))) : 520;
        $imageRow = '<tr><td align="center" style="padding:24px 40px 0;" class="jc-px"><img src="' . $e($imageUrl) . '" alt="" width="' . $show . '" '
                  . 'style="display:block;width:100%;max-width:' . $show . 'px;height:auto;border:0;border-radius:10px;"></td></tr>';
    }

    return <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>{$title}</title>
<style>
  @media (max-width: 620px) {
    .jc-card { border-radius: 0 !important; }
    .jc-px { padding-left: 24px !important; padding-right: 24px !important; }
    .jc-h1 { font-size: 23px !important; }
  }
</style></head>
<body style="margin:0;padding:0;background:#f1f1f3;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f1f1f3;">{$preheader}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f1f3;font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
  <tr><td align="center" style="padding:32px 12px;">
    <table role="presentation" class="jc-card" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;">
      <tr><td align="center" style="background:#0d0d0d;padding:26px 40px 22px;">
        <img src="{$logoSrc}" alt="JC FITNESS" width="150" style="display:block;width:150px;max-width:150px;height:auto;border:0;color:#ffffff;font-size:20px;font-weight:800;letter-spacing:2px;">
      </td></tr>
      <tr><td style="height:4px;line-height:4px;font-size:0;background:#e11d2e;">&nbsp;</td></tr>
      <tr><td class="jc-px" style="padding:34px 40px 0;">
        <table role="presentation" cellpadding="0" cellspacing="0"><tr>
          <td style="background:{$pillBg};color:{$pillFg};font-size:11px;font-weight:800;letter-spacing:1px;padding:5px 11px;border-radius:4px;">{$label}</td>
          <td style="padding-left:12px;font-size:12px;font-weight:600;letter-spacing:1px;color:#8c8c8c;">{$date}</td>
        </tr></table>
        <h1 class="jc-h1" style="margin:18px 0 0;font-size:27px;line-height:1.25;font-weight:800;color:#0d0d0d;">{$title}</h1>
      </td></tr>
      <tr><td class="jc-px" style="padding:22px 40px 0;font-size:15.5px;line-height:1.7;color:#3b3b3f;">
        <p style="margin:0 0 14px;">Hi {$firstName},</p>
        <p style="margin:0;">{$bodyHtml}</p>
      </td></tr>
      {$imageRow}
      <tr><td align="center" class="jc-px" style="padding:32px 40px 36px;">
        <table role="presentation" cellpadding="0" cellspacing="0"><tr>
          <td style="background:#e11d2e;border-radius:8px;">
            <a href="{$ctaUrl}" style="display:inline-block;padding:14px 32px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;">Open JC Fitness &rarr;</a>
          </td>
        </tr></table>
      </td></tr>
      <tr><td class="jc-px" style="padding:0 40px;"><div style="height:1px;line-height:1px;font-size:0;background:#ececec;">&nbsp;</div></td></tr>
      <tr><td align="center" class="jc-px" style="padding:22px 40px 30px;">
        <p style="margin:0;font-size:13px;font-weight:700;color:#3b3b3f;">{$company}</p>
        {$contactHtml}
        <p style="margin:12px 0 0;font-size:11.5px;line-height:1.6;color:#b0b0b0;">You're receiving this because you're part of {$company}.</p>
      </td></tr>
    </table>
  </td></tr>
</table>
</body></html>
HTML;
}

// Registration received — sent right after a public sign-up (Auth::register()),
// with the member's filled-in contract PDF ('registration' copy) attached.
// Account details only — the password is NEVER included.
// $pdfAttached = false when the contract PDF couldn't be made — the email then says
// where to get it instead of promising an attachment that isn't there.
function renderRegistrationReceivedEmail($firstName, $email, $username, $loginUrl, $pdfAttached = true) {
    $pdfLine       = $pdfAttached
        ? 'A copy of your signed membership agreement (registration form, health declaration and Terms &amp; Conditions) is attached as a PDF for your records.'
        : 'Your signed membership agreement (registration form, health declaration and Terms &amp; Conditions) is saved with your account — you can download it from My Profile &rsaquo; Account Details once you can sign in.';
    $firstNameSafe = htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8');
    $emailSafe     = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $usernameSafe  = htmlspecialchars($username ?: '—', ENT_QUOTES, 'UTF-8');
    $badge         = renderBadge('📝 REGISTRATION RECEIVED — PENDING APPROVAL', 'amber');
    $ctaHtml       = renderCtaButton('Go to Login', $loginUrl);
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">Thanks for registering, {$firstNameSafe}!</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Your JC Fitness account has been created and is <strong>pending approval</strong> by branch staff.
            We'll email you again as soon as your membership is active.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr>
              <td style="padding:18px 20px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Name</div>
                <div style="font-size:14.5px;color:#0d0d0d;margin-bottom:10px;">{$firstNameSafe}</div>
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Email (use this to log in)</div>
                <div style="font-size:14.5px;color:#0d0d0d;margin-bottom:10px;">{$emailSafe}</div>
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Username</div>
                <div style="font-size:14.5px;color:#0d0d0d;">{$usernameSafe}</div>
              </td>
            </tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            {$pdfLine}
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Membership approved — sent by approveMember() once staff approve, with the
// final contract PDF (access card, coach, staff) attached.
function renderMembershipApprovedEmail($firstName, $planName, $rfidTag, $validUntilLabel, $dashboardUrl) {
    $firstNameSafe = htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8');
    $planSafe      = htmlspecialchars($planName ?: '—', ENT_QUOTES, 'UTF-8');
    $rfidSafe      = htmlspecialchars($rfidTag ?: '—', ENT_QUOTES, 'UTF-8');
    $validSafe     = htmlspecialchars($validUntilLabel ?: '—', ENT_QUOTES, 'UTF-8');
    $badge         = renderBadge('✅ APPROVED & ACTIVE', 'dark');
    $ctaHtml       = renderCtaButton('Go to Your Dashboard', $dashboardUrl);
    $row = fn($label, $value) => "<tr><td style=\"padding:4px 0;color:#999999;font-size:12.5px;\">{$label}</td><td style=\"padding:4px 0;color:#0d0d0d;font-size:12.5px;text-align:right;\">{$value}</td></tr>";
    $rows = $row('Plan', $planSafe) . $row('Access card (RFID)', $rfidSafe) . $row('Valid until', $validSafe);
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">Welcome aboard, {$firstNameSafe}!</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Your JC Fitness membership has been <strong>approved and is now active</strong>.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$rows}</table></td></tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            Your final membership agreement is attached as a PDF for your records.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Membership agreement signed — sent when an imported member finishes setting up
// their account online (member/complete_registration.php), with the signed
// agreement PDF attached, so every member gets their copy whichever way they joined.
function renderAgreementSignedEmail($firstName, $planName, $memberCode, $dashboardUrl) {
    $firstNameSafe = htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8');
    $planSafe      = htmlspecialchars($planName ?: '—', ENT_QUOTES, 'UTF-8');
    $codeSafe      = htmlspecialchars($memberCode ?: '—', ENT_QUOTES, 'UTF-8');
    $badge         = renderBadge('✍️ AGREEMENT SIGNED', 'dark');
    $ctaHtml       = renderCtaButton('Go to Your Dashboard', $dashboardUrl);
    $row = fn($label, $value) => "<tr><td style=\"padding:4px 0;color:#999999;font-size:12.5px;\">{$label}</td><td style=\"padding:4px 0;color:#0d0d0d;font-size:12.5px;text-align:right;\">{$value}</td></tr>";
    $rows = $row('Member code', $codeSafe) . $row('Plan', $planSafe);
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">You're all set, {$firstNameSafe}!</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Your JC Fitness account is ready and your <strong>membership agreement is signed</strong>.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$rows}</table></td></tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            Your signed membership agreement (registration form, health declaration and Terms &amp; Conditions) is attached as a PDF for your records.
            You can also download it any time from My Profile &rsaquo; Account Details.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Membership renewed — sent after a BA reactivation (brand_ambassador/members.php),
// with that renewal's contract PDF attached. $isActive = false when the payment
// is still pending (membership becomes active once it's confirmed).
function renderMembershipRenewedEmail($firstName, $planName, $rfidTag, $validUntilLabel, $isActive, $dashboardUrl) {
    $firstNameSafe = htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8');
    $planSafe      = htmlspecialchars($planName ?: '—', ENT_QUOTES, 'UTF-8');
    $rfidSafe      = htmlspecialchars($rfidTag ?: '—', ENT_QUOTES, 'UTF-8');
    $validSafe     = htmlspecialchars($validUntilLabel ?: '—', ENT_QUOTES, 'UTF-8');
    $badge         = $isActive ? renderBadge('🔄 RENEWED & ACTIVE', 'dark') : renderBadge('⏳ RENEWAL — PAYMENT PENDING', 'red');
    $statusLine    = $isActive
        ? 'Your JC Fitness membership has been <strong>renewed and is active again</strong>.'
        : 'Your JC Fitness membership renewal has been recorded. It becomes <strong>active once your payment is confirmed</strong>.';
    $ctaHtml       = renderCtaButton('Go to Your Dashboard', $dashboardUrl);
    $row = fn($label, $value) => "<tr><td style=\"padding:4px 0;color:#999999;font-size:12.5px;\">{$label}</td><td style=\"padding:4px 0;color:#0d0d0d;font-size:12.5px;text-align:right;\">{$value}</td></tr>";
    $rows = $row('Plan', $planSafe) . $row('Access card (RFID)', $rfidSafe) . $row('Valid until', $validSafe);
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">Welcome back, {$firstNameSafe}!</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            {$statusLine}
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$rows}</table></td></tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            Your renewal agreement is attached as a PDF for your records.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Membership termination notice — sent when staff terminate a member
// (brand_ambassador/members.php). Account access is already deactivated
// by the time this is sent; this just documents why and what to do next.
function renderTerminationEmail($firstName, $reason, $effectiveDateLabel) {
    $firstNameSafe = htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8');
    $effectiveSafe = htmlspecialchars($effectiveDateLabel, ENT_QUOTES, 'UTF-8');
    $badge         = renderBadge('⚠️ MEMBERSHIP TERMINATED', 'red');

    $reasonHtml = '';
    if (!empty($reason)) {
        $reasonSafe = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
        $reasonHtml = <<<HTML
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr>
              <td style="padding:16px 20px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Reason</div>
                <div style="font-size:14px;color:#0d0d0d;">{$reasonSafe}</div>
              </td>
            </tr>
          </table>
HTML;
    }

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">Your Membership Has Been Terminated</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$firstNameSafe}, your JC Fitness membership was terminated effective <strong>{$effectiveSafe}</strong> and your account access has been deactivated.
          </p>
{$reasonHtml}
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            If you believe this was a mistake, or have questions about any unused membership days or refund eligibility, please contact your home branch's front desk or Club Admin staff.
          </p>
HTML;
    return renderEmailShell($inner);
}

// The sign-in code (Auth::sendTwoFactorCodeEmail): big digits that are easy
// to read and copy (one text run, so a copy is just the 6 digits), how long
// it lasts, and when / on what device it was asked — so a sign-in that
// wasn't them doesn't go unnoticed. All arguments are plain text.
function renderSignInCodeEmail($firstName, $code, $minutes, $whenLabel, $deviceLabel, $resetUrl) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    // Stored names went through sanitize() — decode first so "&#039;" isn't escaped twice
    $first   = $e(html_entity_decode($firstName ?: 'there', ENT_QUOTES, 'UTF-8'));
    $code    = $e(preg_replace('/\D/', '', (string)$code));
    $minutes = (int)$minutes;
    $badge   = renderBadge('🔐 SIGN-IN CODE', 'dark');
    $reset   = $e($resetUrl);

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 10px;color:#0d0d0d;font-size:21px;">Your sign-in code</h2>
          <p style="margin:0 0 20px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$first}, enter this code on the sign-in page to finish signing in to JC Fitness.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px;">
            <tr>
              <td align="center" style="padding:22px 12px;background:#fff6f6;border:1px dashed #f1b6bd;border-radius:12px;">
                <div style="font-family:'Segoe UI',Arial,sans-serif;font-size:36px;font-weight:800;letter-spacing:12px;color:#0d0d0d;padding-left:12px;">{$code}</div>
                <div style="margin-top:8px;font-size:12.5px;color:#9b1c2e;font-weight:600;">Expires in {$minutes} minutes &middot; works once</div>
              </td>
            </tr>
          </table>
          <p style="margin:0 0 20px;color:#888888;font-size:12.5px;line-height:1.6;">
            JC Fitness staff will never ask you for this code &mdash; not by phone, text or chat.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;border:1px solid #eeeeee;border-radius:8px;margin:0 0 18px;">
            <tr>
              <td style="padding:14px 18px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:3px;">Requested</div>
                <div style="font-size:13.5px;color:#0d0d0d;margin-bottom:10px;">{$e($whenLabel)}</div>
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:3px;">Device</div>
                <div style="font-size:13.5px;color:#0d0d0d;">{$e($deviceLabel)}</div>
              </td>
            </tr>
          </table>
          <p style="margin:0;color:#555555;font-size:13px;line-height:1.6;">
            <strong>Didn't try to sign in?</strong> Someone may know your password &mdash;
            <a href="{$reset}" style="color:#e11d2e;font-weight:700;text-decoration:none;">reset it now</a> and let your branch's front desk know.
          </p>
HTML;
    return renderEmailShell($inner);
}

// Sent after a member changes their password (member/profile.php), so a
// change they didn't make doesn't go unnoticed. $whenLabel/$deviceLabel are
// plain text; $resetUrl is the forgot-password page.
function renderPasswordChangedEmail($firstName, $whenLabel, $deviceLabel, $resetUrl) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    // Stored names went through sanitize() — decode first so "&#039;" isn't escaped twice
    $first   = $e(html_entity_decode($firstName ?: 'there', ENT_QUOTES, 'UTF-8'));
    $badge   = renderBadge('🔒 SECURITY NOTICE', 'dark');
    $ctaHtml = renderCtaButton('Reset My Password', $resetUrl);

    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">Your password was changed</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$first}, the password for your JC Fitness account was just changed. Any other devices that were signed in have been signed out.
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr>
              <td style="padding:16px 20px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">When</div>
                <div style="font-size:14px;color:#0d0d0d;margin-bottom:14px;">{$e($whenLabel)}</div>
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;">Device</div>
                <div style="font-size:14px;color:#0d0d0d;">{$e($deviceLabel)}</div>
              </td>
            </tr>
          </table>
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            <strong>Was this you?</strong> Then there's nothing else to do. If it wasn't, reset your password right away and let your branch's front desk know.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// A booked training session changed for the member: their trainer can't make
// it (needs a new time), it was moved, or it was cancelled
// (includes/session_alerts.php). $kind: 'attention' | 'moved' | 'cancelled'.
// $rows: [label => value] plain text, shown in the details box.
function renderSessionAlertEmail($firstName, $kind, $headline, $intro, array $rows, $note = '') {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $badge = [
        'attention' => renderBadge('📅 SESSION NEEDS A NEW TIME', 'amber'),
        'moved'     => renderBadge('📅 SESSION MOVED', 'dark'),
        'cancelled' => renderBadge('📅 SESSION CANCELLED', 'red'),
    ][$kind] ?? renderBadge('📅 SESSION UPDATE', 'dark');
    $row = fn($label, $value) => "<tr><td style=\"padding:4px 0;color:#999999;font-size:12.5px;vertical-align:top;\">{$e($label)}</td><td style=\"padding:4px 0 4px 12px;color:#0d0d0d;font-size:12.5px;text-align:right;\">{$e($value)}</td></tr>";
    $rowsHtml = '';
    foreach ($rows as $label => $value) $rowsHtml .= $row($label, $value);
    $noteHtml = $note !== '' ? "<p style=\"margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;\">{$e($note)}</p>" : '';
    $ctaHtml  = renderCtaButton('View My Schedule', APP_URL . '/member/my_schedule.php');
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">{$e($headline)}</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$e($firstName ?: 'there')}, {$e($intro)}
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$rowsHtml}</table></td></tr>
          </table>
{$noteHtml}
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}

// Staff replied to the member's weekly gym check-in (includes/gym_feedback.php).
// The member answers in the app, where staff see the conversation without their
// name — an email reply would reach the gym's inbox under the member's address.
function renderGymFeedbackReplyEmail($firstName, $weekLabel, $replyText, $senderLabel, $originalText, $url) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $badge     = renderBadge('💬 REPLY TO YOUR FEEDBACK', 'dark');
    $replyHtml = nl2br($e($replyText));
    $original  = trim((string)$originalText);
    if (mb_strlen($original) > 400) $original = mb_substr($original, 0, 400) . '…';
    $origHtml  = $original !== ''
        ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;border-left:3px solid #e5e5e5;">'
        . '<tr><td style="padding:2px 0 2px 14px;"><div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px;">Your feedback</div>'
        . '<div style="font-size:13.5px;color:#666666;line-height:1.6;">' . nl2br($e($original)) . '</div></td></tr></table>'
        : '';
    $ctaHtml = renderCtaButton('Open the conversation', $url);
    $inner = <<<HTML
          {$badge}
          <h2 style="margin:16px 0 12px;color:#0d0d0d;font-size:21px;">The gym replied to your feedback</h2>
          <p style="margin:0 0 16px;color:#555555;font-size:14.5px;line-height:1.65;">
            Hi {$e($firstName ?: 'there')}, thanks for your weekly check-in for the week of {$e($weekLabel)}. Here's the reply:
          </p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 20px;">
            <tr><td style="padding:18px 20px;">
              <div style="color:#333333;font-size:14.5px;line-height:1.7;">{$replyHtml}</div>
              <div style="margin-top:12px;color:#999999;font-size:12.5px;">&mdash; {$e($senderLabel)}</div>
            </td></tr>
          </table>
{$origHtml}
          <p style="margin:0 0 22px;color:#555555;font-size:13.5px;line-height:1.6;">
            To answer, open the conversation in the app &mdash; the team sees your feedback and your replies without your name.
          </p>
{$ctaHtml}
HTML;
    return renderEmailShell($inner);
}
