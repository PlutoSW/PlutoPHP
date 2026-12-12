<?php

namespace Pluto\Mail;

/** Sends UTF-8 plain text through PHP mail() or SMTP. */
final class Mailer
{
    private array $options;

    public function __construct(private string $from, array $options = [])
    {
        self::validateAddress($from);
        $defaults = ['transport' => 'mail', 'host' => '', 'port' => null, 'encryption' => 'tls', 'username' => null, 'password' => null, 'timeout' => 10, 'ca_file' => null, 'ca_path' => null];
        if (array_diff_key($options, $defaults)) throw new \InvalidArgumentException('Unknown mail option');
        $this->options = $options + $defaults;
        $o = $this->options;
        if (!in_array($o['transport'], ['mail', 'smtp'], true)) throw new \InvalidArgumentException('Invalid mail transport');
        if ($o['transport'] === 'smtp') {
            if (!is_string($o['host']) || strlen($o['host']) > 253 || !preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?|\[[0-9a-fA-F:]+\])$/D', $o['host'])) throw new \InvalidArgumentException('Invalid SMTP host');
            if (!in_array($o['encryption'], ['tls', 'ssl', 'none'], true)) throw new \InvalidArgumentException('Invalid SMTP encryption');
            if ($o['port'] !== null && (!is_int($o['port']) || $o['port'] < 1 || $o['port'] > 65535)) throw new \InvalidArgumentException('Invalid SMTP port');
            if ((!is_int($o['timeout']) && !is_float($o['timeout'])) || !is_finite((float) $o['timeout']) || $o['timeout'] <= 0 || $o['timeout'] > 300) throw new \InvalidArgumentException('Invalid SMTP timeout');
            if (($o['username'] === null) !== ($o['password'] === null) || ($o['username'] !== null && (!is_string($o['username']) || $o['username'] === '' || !is_string($o['password']) || $o['password'] === '' || preg_match('/[\x00-\x1f\x7f]/', $o['username'] . $o['password'])))) throw new \InvalidArgumentException('Invalid SMTP credentials');
            if ($o['username'] !== null && $o['encryption'] === 'none') throw new \InvalidArgumentException('SMTP authentication requires TLS');
            foreach (['ca_file', 'ca_path'] as $key) {
                if ($o[$key] !== null && (!is_string($o[$key]) || $o[$key] === '' || str_contains($o[$key], "\0"))) throw new \InvalidArgumentException('Invalid SMTP CA option');
            }
        } elseif (count($options) > (isset($options['transport']) ? 1 : 0)) {
            throw new \InvalidArgumentException('SMTP options require the SMTP transport');
        }
    }

    public function send(string $to, string $subject, string $body): void
    {
        self::validateAddress($to);
        if (preg_match('/[\x00-\x1f\x7f]/', $subject) || !preg_match('//u', $subject) || strlen($subject) > 900) throw new \InvalidArgumentException('Invalid mail subject');
        if (str_contains($body, "\0") || !preg_match('//u', $body)) throw new \InvalidArgumentException('Invalid UTF-8 mail body');
        $subject = self::encodeSubject($subject);
        $body = quoted_printable_encode(str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $body)));
        $headers = ['From' => $this->from, 'Date' => gmdate('D, d M Y H:i:s') . ' +0000', 'MIME-Version' => '1.0', 'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => 'quoted-printable'];
        if ($this->options['transport'] === 'smtp') {
            (new SmtpTransport($this->options))->send($this->from, $to, $subject, $body, $headers);
            return;
        }
        if (!function_exists('mail')) throw new \RuntimeException('PHP mail() is unavailable');
        try {
            $accepted = @mail($to, $subject, $body, $headers);
        } catch (\Throwable $e) {
            throw new \RuntimeException('PHP mail transport failed', 0, $e);
        }
        if (!$accepted) throw new \RuntimeException('Mail transport rejected the message');
    }

    private static function encodeSubject(string $subject): string
    {
        // Encoding all subjects also avoids PHP mail() interpreting control-like input.
        if ($subject === '') return '';
        preg_match_all('/./us', $subject, $matches);
        $chunks = [];
        $chunk = '';
        foreach ($matches[0] as $char) {
            if (strlen($chunk) + strlen($char) > 45) {
                $chunks[] = $chunk;
                $chunk = '';
            }
            $chunk .= $char;
        }
        if ($chunk !== '') $chunks[] = $chunk;
        return implode("\r\n ", array_map(static fn($part) => '=?UTF-8?B?' . base64_encode($part) . '?=', $chunks));
    }

    private static function validateAddress(string $address): void
    {
        if (strlen($address) > 254 || preg_match('/[^\x21-\x7e]|[<>"\\\\]/', $address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('Invalid mail address');
    }
}
