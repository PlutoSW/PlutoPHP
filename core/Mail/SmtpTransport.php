<?php
namespace Pluto\Mail;

/** Internal, single-message SMTP client. */
final class SmtpTransport
{
    private $stream;

    public function __construct(private array $options) {}

    public function send(string $from, string $to, string $subject, string $body, array $headers): void
    {
        $o = $this->options;
        if ($o['encryption'] !== 'none' && !extension_loaded('openssl')) throw new \RuntimeException('SMTP TLS requires the OpenSSL extension');
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'peer_name' => trim($o['host'], '[]'), 'SNI_enabled' => true];
        if ($o['encryption'] !== 'none') {
            if (!defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) throw new \RuntimeException('SMTP TLS 1.2 is unavailable');
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            $ssl['crypto_method'] = $crypto;
        }
        if ($o['ca_file'] !== null) $ssl['cafile'] = $o['ca_file'];
        if ($o['ca_path'] !== null) $ssl['capath'] = $o['ca_path'];
        $port = $o['port'] ?? ($o['encryption'] === 'ssl' ? 465 : ($o['encryption'] === 'tls' ? 587 : 25));
        $scheme = $o['encryption'] === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0; $error = '';
        $this->stream = @stream_socket_client("$scheme://{$o['host']}:$port", $errno, $error, $o['timeout'], STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
        if ($this->stream === false) throw new \RuntimeException("SMTP connection failed ($errno)");
        $seconds = (int) $o['timeout'];
        stream_set_timeout($this->stream, $seconds, (int) (($o['timeout'] - $seconds) * 1000000));
        try {
            $this->readReply([220], 'greeting');
            $capabilities = $this->command('EHLO localhost', [250], 'EHLO');
            if ($o['encryption'] === 'tls') {
                if (!preg_match('/^250[ -]STARTTLS(?:\s|$)/mi', $capabilities)) throw new \RuntimeException('SMTP server does not offer STARTTLS');
                $this->command('STARTTLS', [220], 'STARTTLS');
                if (@stream_socket_enable_crypto($this->stream, true, $crypto) !== true) throw new \RuntimeException('SMTP TLS negotiation failed');
                $capabilities = $this->command('EHLO localhost', [250], 'EHLO after TLS');
            }
            if ($o['username'] !== null) {
                if (!preg_match('/^250[ -]AUTH[ =]([^\r\n]*)/mi', $capabilities, $auth)) throw new \RuntimeException('SMTP server does not offer authentication');
                $methods = preg_split('/\s+/', strtoupper(trim($auth[1])));
                if (in_array('LOGIN', $methods, true)) {
                    $this->command('AUTH LOGIN', [334], 'authentication');
                    $this->command(base64_encode($o['username']), [334], 'authentication');
                    $this->command(base64_encode($o['password']), [235], 'authentication');
                } elseif (in_array('PLAIN', $methods, true)) {
                    $credentials = base64_encode("\0" . $o['username'] . "\0" . $o['password']);
                    $reply = $this->command('AUTH PLAIN ' . $credentials, [235, 334], 'authentication');
                    if (str_starts_with($reply, '334')) $this->command($credentials, [235], 'authentication');
                } else throw new \RuntimeException('SMTP server has no supported authentication method');
            }
            $this->command("MAIL FROM:<$from>", [250], 'MAIL FROM');
            $this->command("RCPT TO:<$to>", [250, 251], 'RCPT TO');
            $this->command('DATA', [354], 'DATA');
            $lines = ["To: $to", "Subject: $subject"];
            foreach ($headers as $name => $value) $lines[] = "$name: $value";
            $message = implode("\r\n", $lines) . "\r\n\r\n" . preg_replace('/\r\n|\r|\n/', "\r\n", $body);
            $message = preg_replace('/(?m)^\./', '..', $message);
            $this->write($message . (str_ends_with($message, "\r\n") ? '' : "\r\n") . ".\r\n");
            $this->readReply([250], 'message acceptance');
            // Acceptance is definitive even if QUIT fails.
            try { $this->command('QUIT', [221], 'QUIT'); } catch (\RuntimeException $ignored) {}
        } finally {
            fclose($this->stream);
        }
    }

    private function command(string $command, array $codes, string $stage): string
    {
        $this->write($command . "\r\n");
        return $this->readReply($codes, $stage);
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($this->stream, $data);
            if ($written === false || $written === 0) throw new \RuntimeException('SMTP connection write failed');
            $data = substr($data, $written);
        }
    }

    private function readReply(array $codes, string $stage): string
    {
        $reply = ''; $expected = null;
        for ($i = 0; $i < 100; $i++) {
            $line = @fgets($this->stream, 4097);
            if ($line === false) {
                $meta = stream_get_meta_data($this->stream);
                throw new \RuntimeException('SMTP ' . $stage . ($meta['timed_out'] ? ' timed out' : ' connection closed'));
            }
            if (!str_ends_with($line, "\r\n") || !preg_match('/^(\d{3})([ -])[^\r\n]*\r\n$/D', $line, $match)) throw new \RuntimeException('Invalid SMTP response during ' . $stage);
            $expected ??= $match[1];
            if ($match[1] !== $expected) throw new \RuntimeException('Invalid SMTP multiline response during ' . $stage);
            $reply .= $line;
            if ($match[2] === ' ') {
                if (!in_array((int) $expected, $codes, true)) throw new \RuntimeException('SMTP ' . $stage . ' rejected with status ' . $expected);
                return $reply;
            }
        }
        throw new \RuntimeException('SMTP response too long during ' . $stage);
    }
}
