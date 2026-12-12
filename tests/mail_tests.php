<?php
namespace Pluto\Mail {
    function mail($to, $subject, $body, $headers) {
        $GLOBALS['mail_call'] = [$to, $subject, $body, $headers];
        return $GLOBALS['mail_result'];
    }
}
namespace {
require dirname(__DIR__) . '/core/bootstrap.php';
use Pluto\Mail\Mailer;
function check($condition, $message) { if (!$condition) throw new \RuntimeException($message); }
function fails(callable $fn, string $class, string $message = '') {
    try { $fn(); } catch (\Throwable $e) { check($e instanceof $class && str_contains($e->getMessage(), $message), 'Unexpected error: ' . $e->getMessage()); return; }
    throw new \RuntimeException('Expected failure: ' . $message);
}
function server(string $scenario): array {
    $process = proc_open([PHP_BINARY, __DIR__ . '/mail_server.php', $scenario], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Could not start SMTP peer');
    fclose($pipes[0]);
    $port = (int) fgets($pipes[1]);
    check($port > 0, 'SMTP peer did not start');
    return [$process, $pipes, $port];
}
function finishServer(array $server): string {
    [$process, $pipes] = $server;
    $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process) === 0, 'SMTP peer failed: ' . $errors);
    return base64_decode(trim($output), true) ?: '';
}
$GLOBALS['mail_result'] = true;
(new Mailer('sender@example.com'))->send('to@example.com', 'Héllo', "one\ntwo");
check(str_contains($GLOBALS['mail_call'][1], '=?UTF-8?B?') && $GLOBALS['mail_call'][3]['From'] === 'sender@example.com', 'PHP mail headers');
$GLOBALS['mail_result'] = false;
fails(fn() => (new Mailer('sender@example.com'))->send('to@example.com', 'Subject', 'Body'), \RuntimeException::class, 'rejected');
foreach (["sender@example.com\r\nBcc: a@b.com", '"a<b"@example.com'] as $bad) fails(fn() => new Mailer($bad), \InvalidArgumentException::class);
$mail = new Mailer('sender@example.com');
fails(fn() => $mail->send('to@example.com', "subject\nBcc: x", 'Body'), \InvalidArgumentException::class);
fails(fn() => $mail->send('to@example.com', 'subject', "body\0"), \InvalidArgumentException::class);
fails(fn() => new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => "localhost\r\nX"]), \InvalidArgumentException::class);
fails(fn() => new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => 'localhost', 'encryption' => 'none', 'username' => 'u', 'password' => 'p']), \InvalidArgumentException::class, 'requires TLS');
fails(fn() => new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => 'localhost', 'verify_peer' => false]), \InvalidArgumentException::class);
$server = server('success');
(new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $server[2], 'encryption' => 'none']))->send('to@example.com', 'Héllo', "first\n.dot\n\n");
$transcript = finishServer($server);
check(str_contains($transcript, "MAIL FROM:<sender@example.com>\r\nRCPT TO:<to@example.com>\r\nDATA\r\n"), 'SMTP envelope');
check(str_contains($transcript, "first\r\n..dot\r\n\r\n.\r\n") && str_contains($transcript, 'Content-Transfer-Encoding: quoted-printable'), 'SMTP message encoding');
$server = server('reject');
$mail = new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $server[2], 'encryption' => 'none']);
fails(fn() => $mail->send('to@example.com', 'Subject', 'Body'), \RuntimeException::class, '550');
finishServer($server);
$server = server('malformed');
$mail = new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $server[2], 'encryption' => 'none']);
fails(fn() => $mail->send('to@example.com', 'Subject', 'Body'), \RuntimeException::class, 'multiline');
finishServer($server);
if (!extension_loaded('openssl')) {
    $mail = new Mailer('sender@example.com', ['transport' => 'smtp', 'host' => 'localhost']);
    fails(fn() => $mail->send('to@example.com', 'Subject', 'Body'), \RuntimeException::class, 'OpenSSL');
}
echo "Mail tests passed\n";
}
