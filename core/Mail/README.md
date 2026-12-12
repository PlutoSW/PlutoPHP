# Mail

No Composer packages are required. The existing API uses PHP's configured `mail()` transport:

```php
$mail = new \Pluto\Mail\Mailer('sender@example.com');
$mail->send('recipient@example.com', 'Subject', 'Plain text');
```

For SMTP, use the optional second constructor argument:

```php
$mail = new \Pluto\Mail\Mailer('sender@example.com', [
    'transport' => 'smtp',
    'host' => 'smtp.example.com',
    'port' => 587,
    'encryption' => 'tls', // STARTTLS (default); 'ssl' is implicit TLS
    'username' => 'smtp-user',
    'password' => 'smtp-password',
    'timeout' => 10, // seconds
    // 'ca_file' => '/path/to/ca.pem', // optional private CA
    // 'ca_path' => '/path/to/ca-directory',
]);
$mail->send('recipient@example.com', 'Subject', 'Plain text');
```

Credentials must be supplied together and require TLS. The OpenSSL PHP extension and a trusted certificate are required for TLS; only TLS 1.2/1.3 are enabled, and peer and hostname verification cannot be disabled. `tls` requires STARTTLS and does not fall back to plaintext. `ssl` uses implicit TLS. Default ports are 587 (`tls`), 465 (`ssl`), and 25 (`none`). `none` is explicit, unauthenticated plaintext and should only be used on a trusted network. Supported authentication methods are LOGIN and PLAIN, negotiated after TLS. Never put credentials in source control.

One ASCII mailbox each for sender and recipient is supported; display names, multiple recipients, SMTPUTF8, attachments and HTML are not supported. Subject and body must be valid UTF-8; subject controls and body NUL are rejected. Subjects use encoded words; bodies use quoted-printable. Invalid inputs/options throw `InvalidArgumentException`; transport failures throw `RuntimeException`. A successful return means the local mail transport or SMTP server accepted the message, **not** that it was delivered. A timeout or disconnect after sending DATA may leave acceptance unknown; blindly retrying could duplicate a message. `mail()` requires PHP's own mail configuration. The server, TLS extension, network and local sendmail are not provided by this library.

Run `php tests/mail_tests.php` for self-contained mock and loopback tests. These do not test an actual mail server or TLS certificate chain.
