/* JC Fitness — shared branded confirmation icon for SweetAlert2 (used by member/ and trainer/) */
(function () {
    if (window.JC_CONFIRM_ICON) return; // already injected (e.g. loaded twice on one page)

    window.JC_CONFIRM_ICON = '<i class="fas fa-dumbbell"></i>';

    var style = document.createElement('style');
    style.textContent = [
        '.swal2-icon.swal2-question,',
        '.swal2-icon.swal2-warning,',
        '.swal2-icon.swal2-info {',
        '  border: none;',
        '  background:',
        '    radial-gradient(circle at 30% 24%, rgba(255,255,255,.45) 0%, rgba(255,255,255,0) 50%),',
        '    linear-gradient(155deg, #ff5f5f 0%, #dc3545 55%, #a41f2f 100%);',
        '  box-shadow:',
        '    0 14px 26px -10px rgba(180,30,45,.6),',
        '    inset 0 -6px 10px rgba(0,0,0,.18),',
        '    inset 0 3px 5px rgba(255,255,255,.3);',
        '  position: relative;',
        '  isolation: isolate;',
        '  animation: jcIconPop .55s cubic-bezier(.34,1.56,.64,1) both;',
        '}',
        '.swal2-icon.swal2-question::after,',
        '.swal2-icon.swal2-warning::after,',
        '.swal2-icon.swal2-info::after {',
        '  content: "";',
        '  position: absolute;',
        '  inset: -9px;',
        '  border-radius: 50%;',
        '  border: 2px solid rgba(220,53,69,.45);',
        '  animation: jcRingPulse 2.4s ease-out .35s infinite;',
        '  z-index: -1;',
        '}',
        '.swal2-icon.swal2-question .swal2-icon-content,',
        '.swal2-icon.swal2-warning .swal2-icon-content,',
        '.swal2-icon.swal2-info .swal2-icon-content {',
        '  color: #fff;',
        '  font-size: 2.1rem;',
        '  transform: rotate(-12deg);',
        '  filter: drop-shadow(0 2px 2px rgba(0,0,0,.28));',
        '}',
        '@keyframes jcIconPop {',
        '  0%   { transform: scale(.4) rotate(-24deg); opacity: 0; }',
        '  65%  { transform: scale(1.08) rotate(5deg); opacity: 1; }',
        '  100% { transform: scale(1) rotate(0deg); opacity: 1; }',
        '}',
        '@keyframes jcRingPulse {',
        '  0%   { transform: scale(.9);  opacity: .55; }',
        '  100% { transform: scale(1.45); opacity: 0; }',
        '}'
    ].join('\n');
    document.head.appendChild(style);
})();
