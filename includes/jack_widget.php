<?php
// ============================================
// JACK — JC FITNESS FAQ ASSISTANT
// Self-contained floating widget (markup only — styles/behavior live in
// assets/css/chatbot.css and assets/js/chatbot.js). Included at the end
// of index.php, right before </body>, so it floats over the whole page
// without touching any existing section markup.
// ============================================

// index.php's normal render path never loads the Session class (only
// the inquiry POST handler pulls in database.php) — pull it in here so
// the inquiry handoff can prefill name/email for a member who's staying
// logged in while browsing the public site. Read-only, no session writes.
require_once __DIR__ . '/session.php';
$_jack_user = null;
if (isset($session) && $session->isLoggedIn()) {
    $_jack_user = [
        'name'  => trim($session->getUserName()),
        'email' => $session->getUserEmail(),
    ];
}
?>
<link rel="stylesheet" href="<?= defined('BASE_URL') ? rtrim(BASE_URL, '/') : '' ?>/assets/css/chatbot.css?v=<?= @filemtime(__DIR__ . '/../assets/css/chatbot.css') ?: time() ?>" />

<button type="button" id="jack-launcher" aria-label="Open Jack, the JC Fitness FAQ Assistant" aria-haspopup="dialog" aria-controls="jack-panel">
    <img src="<?= defined('BASE_URL') ? rtrim(BASE_URL, '/') : '' ?>/assets/images/chatbot.png" alt="" aria-hidden="true" />
    <span class="jack-badge" aria-hidden="true"></span>
</button>

<section id="jack-panel" role="dialog" aria-label="Jack, the JC Fitness FAQ Assistant" aria-hidden="true">
    <header class="jack-header">
        <div class="jack-avatar" aria-hidden="true"><img src="<?= defined('BASE_URL') ? rtrim(BASE_URL, '/') : '' ?>/assets/images/chatbot.png" alt="" /></div>
        <div class="jack-title">
            <div class="jack-name">Jack</div>
            <div class="jack-subtitle">JC Fitness FAQ Assistant</div>
        </div>
        <button type="button" class="jack-close" id="jack-close" aria-label="Close chat">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </header>

    <div class="jack-body" id="jack-body" role="log" aria-live="polite"></div>

    <form class="jack-inputbar" id="jack-form" autocomplete="off">
        <input type="text" id="jack-input" name="jack-input" placeholder="Ask Jack something..." aria-label="Type your question for Jack" maxlength="500" />
        <button type="submit" id="jack-send" aria-label="Send message">
            <i class="fas fa-paper-plane" aria-hidden="true"></i>
        </button>
    </form>
</section>

<script>
window.BASE_URL = <?= json_encode(defined('BASE_URL') ? rtrim(BASE_URL, '/') : '') ?>;
window.JACK_USER = <?= json_encode($_jack_user) ?>;
</script>
<script src="<?= defined('BASE_URL') ? rtrim(BASE_URL, '/') : '' ?>/assets/js/chatbot.js?v=<?= @filemtime(__DIR__ . '/../assets/js/chatbot.js') ?: time() ?>" defer></script>
