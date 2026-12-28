<?php
// ============================================================
// JcSmtp — PHPMailer's SMTP client, with the mail transaction pipelined.
//
// Gmail answers every SMTP command after a fixed ~200ms, but answers a whole
// batch of pipelined commands in that same ~200ms (measured: 1 NOOP = 230ms,
// 5 pipelined NOOPs = 230ms). Stock PHPMailer sends each message as
// RSET / MAIL / RCPT / DATA / body+"." — five waits, ~1.1s per email before
// Gmail even looks at the message. When the server advertises PIPELINING and
// CHUNKING (RFC 2920 / RFC 3030 — Gmail does), this sends
//     MAIL FROM + RCPT TO + BDAT <size> LAST + message
// in ONE write and reads the replies back: one wait per email. The RSET
// PHPMailer issues after every kept-alive send is skipped unless a
// transaction actually failed (a finished transaction needs no reset).
//
// Servers without those extensions get stock PHPMailer behaviour.
// Used by jcMailer() in mailer.php via setSMTPInstance().
// ============================================================

use PHPMailer\PHPMailer\SMTP;

class JcSmtp extends SMTP
{
    /** @var string[]|null Envelope commands buffered for the pipelined send. */
    private $pipe = null;
    /** True while a transaction is open or ended in failure — RSET is then needed. */
    private $dirty = false;

    private function canPipeline(): bool
    {
        return $this->getServerExt('PIPELINING') && $this->getServerExt('CHUNKING');
    }

    public function mail($from)
    {
        $this->dirty = true;
        if (!$this->canPipeline()) {
            $this->pipe = null;
            return parent::mail($from);
        }
        $this->pipe = ['MAIL FROM:<' . $from . '>' . ($this->do_smtputf8 ? ' SMTPUTF8' : '') . ($this->do_verp ? ' XVERP' : '')];
        return true;
    }

    public function recipient($address, $dsn = '')
    {
        if ($this->pipe === null) {
            return parent::recipient($address, $dsn);
        }
        if (!empty($dsn)) {
            // DSN options aren't used by this app — send the envelope the stock way.
            $ok = $this->flushEnvelope();
            return $ok && parent::recipient($address, $dsn);
        }
        $this->pipe[] = 'RCPT TO:<' . $address . '>';
        return true;
    }

    public function data($msg_data)
    {
        if ($this->pipe === null) {
            $ok = parent::data($msg_data);
            $this->dirty = !$ok;
            return $ok;
        }

        // Normalise line endings the way SMTP::data() does; BDAT sends bytes as-is.
        $msg = preg_replace('/\r\n|\r|\n/', "\r\n", (string)$msg_data);
        if (substr($msg, -2) !== "\r\n") {
            $msg .= "\r\n";
        }
        // PHPMailer already keeps lines within the 998-char SMTP limit (it
        // switches to quoted-printable otherwise); if one ever slips through,
        // let stock DATA wrap it.
        if (preg_match('/[^\r\n]{999}/', $msg)) {
            $ok = $this->flushEnvelope() && parent::data($msg_data);
            $this->dirty = !$ok;
            return $ok;
        }

        $cmds = $this->pipe;
        $this->pipe = null;
        if (!$this->connected()) {
            $this->setError('Called DATA without being connected');
            return false;
        }
        if (!$this->writeAll(implode(static::LE, $cmds) . static::LE . 'BDAT ' . strlen($msg) . ' LAST' . static::LE . $msg)) {
            $this->setError('Failed to write message to the server');
            return false;
        }

        // One reply per command, in order: MAIL, each RCPT, then BDAT. All
        // are read even after a failure so the connection stays in sync.
        $failed = null;
        foreach ($cmds as $i => $cmd) {
            $r = $this->readReply();
            $expect = $i === 0 ? [250] : [250, 251];
            if ($failed === null && !in_array($r['code'], $expect, true)) {
                $failed = [$i === 0 ? 'MAIL FROM' : 'RCPT TO', $r];
            }
        }
        $savetimelimit = $this->Timelimit;
        $this->Timelimit *= 2;   // like SMTP::data(): the final reply waits for Gmail to accept the message
        $r = $this->readReply();
        $this->Timelimit = $savetimelimit;
        if ($failed === null && $r['code'] !== 250) {
            $failed = ['DATA END', $r];
        }

        if ($failed !== null) {
            [$command, $fr] = $failed;
            $this->setError("$command command failed", $fr['detail'], $fr['code'], $fr['code_ex']);
            return false;   // dirty stays true — the next reset() really sends RSET
        }
        $this->last_reply = $r['raw'];
        $this->recordLastTransactionID();
        $this->setError('');
        $this->dirty = false;
        return true;
    }

    public function reset()
    {
        $this->pipe = null;
        if (!$this->dirty) {
            return true;   // last transaction completed — nothing to reset
        }
        $ok = parent::reset();
        $this->dirty = !$ok;
        return $ok;
    }

    public function close()
    {
        $this->pipe = null;
        $this->dirty = false;
        parent::close();
    }

    // Send the buffered envelope (pipelined, without the message) and check
    // the replies — used when falling back to the stock DATA path.
    private function flushEnvelope(): bool
    {
        $cmds = $this->pipe ?: [];
        $this->pipe = null;
        if (!$cmds) return true;
        if (!$this->connected() || !$this->writeAll(implode(static::LE, $cmds) . static::LE)) {
            $this->setError('Failed to write envelope to the server');
            return false;
        }
        $ok = true;
        foreach ($cmds as $i => $cmd) {
            $r = $this->readReply();
            if ($ok && !in_array($r['code'], $i === 0 ? [250] : [250, 251], true)) {
                $this->setError(($i === 0 ? 'MAIL FROM' : 'RCPT TO') . ' command failed', $r['detail'], $r['code'], $r['code_ex']);
                $ok = false;
            }
        }
        return $ok;
    }

    private function writeAll(string $data): bool
    {
        $len = strlen($data);
        for ($off = 0; $off < $len; ) {
            $n = $this->client_send($off === 0 ? $data : substr($data, $off), 'BDAT');
            if (!$n) return false;
            $off += $n;
        }
        return true;
    }

    // Read one reply and split it the way SMTP::sendCommand() does.
    private function readReply(): array
    {
        $raw = $this->get_lines();
        $this->edebug('SERVER -> CLIENT: ' . $raw, self::DEBUG_SERVER);
        if (preg_match('/^(\d{3})[ -](?:(\d\.\d\.\d{1,2}) )?/', $raw, $m)) {
            $code   = (int)$m[1];
            $codeEx = $m[2] ?? null;
            $detail = preg_replace("/{$code}[ -]" . ($codeEx ? str_replace('.', '\\.', $codeEx) . ' ' : '') . '/m', '', $raw);
        } else {
            $code   = (int)substr($raw, 0, 3);
            $codeEx = null;
            $detail = substr($raw, 4);
        }
        return ['code' => $code, 'code_ex' => $codeEx, 'detail' => $detail, 'raw' => $raw];
    }
}
