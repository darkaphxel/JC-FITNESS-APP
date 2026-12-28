<?php
// TCPDF + FPDI, loaded only when a member PDF is actually rendered
// (see jcRenderMemberPdf() in includes/registration_pdf.php).
require_once __DIR__ . '/lib/tcpdf/tcpdf.php';
require_once __DIR__ . '/lib/fpdi/src/autoload.php';

/** FPDI + TCPDF without TCPDF's hidden "Powered by TCPDF" text on the last page. */
class JcMemberPdfDocument extends \setasign\Fpdi\Tcpdf\Fpdi {
    public function __construct(...$args) {
        parent::__construct(...$args);
        // TCPDF's constructor sets this back to true, so a property default isn't enough.
        $this->tcpdflink = false;
    }
}
