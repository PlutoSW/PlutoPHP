<?php
// Loopback-only SMTP test peer; launched by mail_tests.php.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$server) exit(1);
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n";
flush();
$client = stream_socket_accept($server, 10);
if (!$client) exit(2);
stream_set_timeout($client, 10);
fwrite($client, "220 test ESMTP\r\n");
$transcript = '';
while (($line = fgets($client)) !== false) {
    $transcript .= $line;
    if (str_starts_with($line, 'EHLO ')) fwrite($client, $argv[1] === 'malformed' ? "250-test\r\n550 wrong code\r\n" : "250-test\r\n250 SIZE 100000\r\n");
    elseif (str_starts_with($line, 'MAIL FROM:')) fwrite($client, "250 OK\r\n");
    elseif (str_starts_with($line, 'RCPT TO:')) fwrite($client, $argv[1] === 'reject' ? "550 Rejected\r\n" : "251 Forward\r\n");
    elseif ($line === "DATA\r\n") {
        fwrite($client, "354 Continue\r\n");
        while (($line = fgets($client)) !== false) {
            $transcript .= $line;
            if ($line === ".\r\n") break;
        }
        fwrite($client, "250 Accepted\r\n");
    } elseif ($line === "QUIT\r\n") { fwrite($client, "221 Bye\r\n"); break; }
    else { fwrite($client, "500 Unexpected\r\n"); break; }
}
fclose($client); fclose($server);
echo base64_encode($transcript) . "\n";
