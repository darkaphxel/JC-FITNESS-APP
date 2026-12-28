<?php
// ============================================================
// JC Fitness — Privacy Policy (single source, trusted static HTML)
//
// Shown by the sign-up form's "Privacy Policy" link (login.php, legal modal)
// and by BA Add Member's Terms step (brand_ambassador/members.php), where the
// member gives the same consent at the counter. Edit the wording here only.
// ============================================================

function jcPrivacyPolicyHtml(): string {
    return <<<'HTML'
                <div class="legal-modal-updated">Last updated: October 2026</div>
                <p>This policy explains what information JC Fitness collects when you register and use your membership, and how it is used.</p>

                <h4>1. Information We Collect</h4>
                <ul>
                    <li><strong>Account information:</strong> name, email, contact number, and password (or your Google account identity, if you sign up with Google).</li>
                    <li><strong>Health & fitness information:</strong> height, weight, fitness level, fitness goals, health conditions, and emergency contact — collected to personalize your program and for safety during training.</li>
                    <li><strong>Health declaration (PARQ):</strong> your Yes/No answers to the Physical Activity Readiness Questionnaire — collected for your safety during physical activity. Only branch staff handling your membership can see them.</li>
                    <li><strong>Payment information:</strong> payment method, reference numbers, and proof of payment for the membership plan you select.</li>
                    <li><strong>Usage information:</strong> attendance, workout sessions, and progress recorded through your membership.</li>
                </ul>

                <h4>2. How We Use Your Information</h4>
                <p>Your information is used to create and manage your membership, match you with a suitable trainer, schedule sessions, process payments, and send you updates about your account — such as approvals, workouts, and appointments — through in-app notifications or email.</p>

                <h4>3. Trainer & Staff Access</h4>
                <p>Your assigned trainer can see the fitness and health information needed to build your program. Branch staff (Club Admins, Project Managers) can access your membership and payment status to manage your account. Your information is not sold to third parties.</p>

                <h4>4. Data Security</h4>
                <p>Passwords are stored using one-way hashing and are never kept in plain text. Access to member data is restricted to staff roles that need it to do their job.</p>

                <h4>5. Data Retention</h4>
                <p>Your account and membership history are retained for as long as your account is active, and for a reasonable period afterward for record-keeping purposes.</p>

                <h4>6. Your Rights</h4>
                <p>You can review and update most of your information from your member profile at any time. To request a correction or deletion of information your profile doesn't let you edit directly, contact your branch's staff.</p>

                <h4>7. Cookies & Local Storage</h4>
                <p>The registration form temporarily saves your in-progress answers in your own browser — not on our servers — so you don't lose your progress if you refresh the page. This draft is cleared automatically once registration is complete.</p>

                <h4>8. Third-Party Sign-In (Google)</h4>
                <p>If you sign up or log in with Google, we receive your verified email and name from Google to create your account. We never receive or store your Google password.</p>

                <h4>9. Bot Protection (Google reCAPTCHA)</h4>
                <p>To keep accounts and our forms safe from automated abuse, our sign-in, sign-up, password reset and inquiry forms use Google reCAPTCHA. reCAPTCHA works by collecting hardware and software information, such as device and browser data, and sending it to Google for analysis; it may also store a cookie in your browser for this purpose. Google uses this information to improve reCAPTCHA and for general security purposes, not for personalized advertising. Its use is subject to Google's <a href="https://policies.google.com/privacy" target="_blank" rel="noopener">Privacy Policy</a> and <a href="https://policies.google.com/terms" target="_blank" rel="noopener">Terms of Service</a>.</p>

                <h4>10. Changes to This Policy</h4>
                <p>This policy may be updated from time to time; the "last updated" date above reflects the latest revision.</p>

                <h4>11. Contact</h4>
                <p>Questions about how your data is handled can be directed to your home branch's front desk or Club Admin staff.</p>
HTML;
}
