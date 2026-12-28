<?php
// ============================================================
// JC Fitness — registration contract wording (single source)
//
// Copied word for word from storage/templates/Jc.pdf (the template's own
// wording and typos kept): page 1 Risk & Release + Parental Consent, page 2
// PARQ health declaration. Used by the sign-up form (login.php),
// Auth::register() validation, and the member PDF (includes/registration_pdf.php).
// The 12 Terms & Conditions items live in the database (terms_version_items,
// see jcActiveTermsVersion()) because they are versioned per acceptance.
//
// JC_PARQ_FORM_VERSION is stored on every member_health_declarations row —
// bump it if the PARQ wording ever changes.
// ============================================================

if (!defined('JC_PARQ_FORM_VERSION')) {
    define('JC_PARQ_FORM_VERSION', 'Jc.pdf-p2-2026-09');
}

function jcRegistrationContent(): array {
    return [
    'parq_intro' => 'We care about your health and safety, and before beginning any physical activity program, it is important to assess your health status. With this in mind, we would like you to complete the Physical Activity Readiness Questionnaire (PARQ) below. The purpose of this questionnaire is to identify any factors that may increase the risk of injury or health problems during physical activity.',
    'parq_questions' => [
        'Has your doctor ever said that you have a heart condition and that you should only do physical activity recommended by a doctor?',
        'Do you feel pain in your chest when you do physical activity?',
        'In the past month, have you had chest pain when you were not doing physical activity?',
        'Do you lose your balance because of dizziness or do you ever lose consciousness?',
        'Do you have a bone or joint problem that could be made worse by a change in your physical activity?',
        'Is your doctor currently prescribing drugs for your blood pressure or heart condition?',
        'Do you know of any other reason why you should not do physical activity?',
    ],
    'parq_sample_note' => 'Please note that this is only a sample PARQ and is not intended to be used as a substitute for professional medical advice. Before starting any new physical activity, it\'s important to consult with a doctor to ensure your safety and wellbeing.',
    'parq_yes_notice' => 'If you answered “yes” to any of the above questions, we strongly recommend that you must consult with your doctor before beginning any physical activity program.',
    'parq_declaration' => 'I have answered the questions above truthfully and have not withheld any information that may affect my ability to participate in physical activity.',
    'risk_title' => 'JC FITNESS RISK AND RELEASE',
    'risk_paragraphs' => [
        'At JC Fitness, we are dedicated to providing a safe and effective workout environment for all our members. While we take every precaution to ensure a safe and enjoyable experience, participating in physical fitness activities and using gym equipment and facilities carries with it certain inherent risks. These risks may result from personal actions or inactions, actions or inactions of other members, or the conditions of the equipment and facilities.',
        'By joining JC Fitness, you acknowledge and assume these risks, and agree to release and hold harmless JC Fitness, its owners, operators, employees, agents, and affiliates, from any and all claims, damages, liabilities, costs, or Expenses that may arise from your use of the gym facilities, equipments and other gym services such as personal training. You also agree to comply with all gym rules and instructions and to promptly report any injuries or damages to the appropriate personnel.',
        'This Risk and Release agreement is binding upon you, your heirs, executors, and assigns, and will inure to the benefit of JC Fitness. Your membership and use of JC Fitness facilities constitutes your acceptance of this agreement.',
        'I acknowledge that I have carefully read the "Release of Liability and Assumptions of Risk" agreement and understand its provisions. By signing this agreement, I acknowledge that I am voluntarily giving up certain rights and understand that I am assuming inherent risks associated with using JC Fitness facilities and equipment. I sign this agreement freely and without any coercion or inducement. Additionally, I affirm that I have reviewed and Understand the terms and conditions set forth in the document titled "JC FITNESS Terms & Conditions."',
    ],
    'consent_title' => 'PARENTAL CONSENT FOR MINORS',
    'consent_intro' => 'The club does not accept membership applications from individuals who are under the age of 14. For those who are 14 or older but under the age of 18. The consent of a parent or guardian is required prior to joining. As the responsible guardian of the minor named above, I acknowledge the following:',
    'consent_bullets' => [
        'I provide my explicit authorization for the named minor to engage in club activities during staffed hours and under the supervision of club personnel.',
        'Both the minor and I have read and comprehended the "Membership Terms and Conditions" and "Safety Policies and Warnings" applicable to club membership.',
    ],
    'consent_closing' => 'By signing this document, I agree to be bound by the "Membership Terms and Conditions" and "Safety Policies and Warnings" along with the named minor.',
    ];
}
