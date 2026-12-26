<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use RuntimeException;

/**
 * Ren PHP SMTP-klient (SSL/TLS via stream_socket_client, 0 vendor/-beroenden)
 * för Miss Hosting SMTP (Magic Link-inloggning & familjeinbjudningar).
 */
final class Mailer
{
    private string $host;
    private int $port;
    private string $encryption;
    private string $username;
    private string $password;
    private string $fromEmail;
    private string $fromName;
    private int $timeoutSeconds;

    public function __construct(?int $timeoutSeconds = null)
    {
        $this->host = (string) Config::require('smtp.host');
        $this->port = (int) Config::get('smtp.port', 465);
        $this->encryption = strtolower((string) Config::get('smtp.encryption', 'ssl'));
        $this->username = (string) Config::get('smtp.username', '');
        $this->password = (string) Config::get('smtp.password', '');
        $this->fromEmail = (string) Config::require('smtp.from_email');
        $this->fromName = (string) Config::get('smtp.from_name', 'Min Ekonomi');
        $this->timeoutSeconds = $timeoutSeconds ?? 15;
    }

    public function sendMagicLink(
        string $toEmail,
        string $displayName,
        string $loginUrl,
        string $verificationCode,
        string $deviceName,
        int $ttlMinutes
    ): void {
        $subject = sprintf('Din inloggningslänk till Min Ekonomi (kod: %s)', $verificationCode);
        $cleanName = trim($displayName);
        $firstName = $cleanName !== '' ? explode(' ', $cleanName)[0] : '';
        $greeting = $firstName !== '' ? "Hej {$firstName}!" : 'Hej!';
        $safeGreeting = htmlspecialchars($greeting, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $safeDevice = htmlspecialchars($deviceName !== '' ? $deviceName : 'Okänd enhet', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $safeUrl = htmlspecialchars($loginUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $safeCode = htmlspecialchars($verificationCode, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $textBody = implode("\n", [
            'Min Ekonomi — Logga in på ditt konto',
            '',
            $greeting,
            sprintf('En inloggning begärdes från %s.', $deviceName !== '' ? $deviceName : 'Okänd enhet'),
            '',
            sprintf('Kontrollkod: %s', $verificationCode),
            '(Jämför koden med den som visas på din andra enhet.)',
            '',
            sprintf('Öppna länken nedan för att logga in (giltig i %d minuter):', $ttlMinutes),
            $loginUrl,
            '',
            'Om du inte begärde denna inloggning kan du ignorera detta mejl.',
        ]);

        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="sv">
<head>
<meta charset="UTF-8">
<title>Logga in i Min Ekonomi</title>
</head>
<body style="margin:0;padding:0;background-color:#F8FAFC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0F172A;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#F8FAFC;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
          <tr>
            <td style="padding:28px 28px 16px 28px;">
              <div style="font-size:18px;font-weight:700;color:#0F766E;letter-spacing:-0.01em;">Min Ekonomi</div>
              <h1 style="margin:12px 0 8px 0;font-size:22px;line-height:1.3;color:#0F172A;">Logga in på ditt konto</h1>
              <p style="margin:0;font-size:15px;line-height:1.6;color:#475569;">
                {$safeGreeting} En inloggning begärdes från <strong>{$safeDevice}</strong>.
              </p>
            </td>
          </tr>
          <tr>
            <td style="padding:8px 28px 20px 28px;">
              <div style="background-color:#F0FDFA;border:1px solid #99F6E4;border-radius:12px;padding:16px;text-align:center;">
                <div style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#0F766E;margin-bottom:6px;">Kontrollkod</div>
                <div style="font-size:32px;font-weight:700;letter-spacing:0.14em;color:#0F172A;font-variant-numeric:tabular-nums;">{$safeCode}</div>
                <div style="font-size:13px;color:#475569;margin-top:6px;">Jämför koden med den som visas på din andra enhet.</div>
              </div>
            </td>
          </tr>
          <tr>
            <td style="padding:0 28px 24px 28px;text-align:center;">
              <a href="{$safeUrl}" style="display:inline-block;background-color:#0F766E;color:#FFFFFF;text-decoration:none;font-size:15px;font-weight:600;padding:13px 28px;border-radius:10px;">
                Logga in i Min Ekonomi
              </a>
            </td>
          </tr>
          <tr>
            <td style="padding:0 28px 28px 28px;">
              <p style="margin:0 0 10px 0;font-size:13px;line-height:1.5;color:#475569;">
                Länken är giltig i <strong>{$ttlMinutes} minuter</strong> och kan bara användas en gång. Om du inte begärde denna inloggning kan du ignorera mejlet.
              </p>
              <p style="margin:0;font-size:12px;line-height:1.5;color:#64748B;word-break:break-all;">
                Fungerar inte knappen? Kopiera och klistra in länken i din webbläsare:<br>
                <a href="{$safeUrl}" style="color:#0F766E;">{$safeUrl}</a>
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        $this->send($toEmail, $subject, $textBody, $htmlBody);
    }

    public function sendInvitation(
        string $toEmail,
        string $familyName,
        string $roleLabel,
        string $inviteUrl,
        int $ttlHours
    ): void {
        $subject = sprintf('Inbjudan till %s i Min Ekonomi', $familyName);
        $safeFamily = htmlspecialchars($familyName, ENT_QUOTES, 'UTF-8');
        $safeRole = htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($inviteUrl, ENT_QUOTES, 'UTF-8');

        $textBody = implode("\n", [
            'Hej!',
            '',
            sprintf('Du har blivit inbjuden till familjen "%s" i Min Ekonomi som %s.', $familyName, $roleLabel),
            '',
            'Acceptera inbjudan via länken nedan:',
            $inviteUrl,
            '',
            sprintf('Inbjudan är giltig i %d timmar.', $ttlHours),
        ]);

        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="sv">
<head><meta charset="UTF-8"><title>Inbjudan – Min Ekonomi</title></head>
<body style="margin:0;padding:24px;background:#F8FAFC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0F172A;">
  <div style="max-width:520px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;padding:32px;">
    <p style="margin:0 0 8px 0;font-size:12px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;color:#0F766E;">Min Ekonomi</p>
    <h1 style="margin:0 0 16px 0;font-size:20px;font-weight:600;color:#0F172A;">Du är inbjuden till {$safeFamily}</h1>
    <p style="margin:0 0 20px 0;font-size:14px;line-height:1.6;color:#475569;">
      Du har fått en inbjudan att ansluta till <strong>{$safeFamily}</strong> med rollen <strong>{$safeRole}</strong>.
    </p>
    <p style="margin:0 0 24px 0;text-align:center;">
      <a href="{$safeUrl}" style="display:inline-block;padding:12px 24px;background:#0F766E;color:#FFFFFF;text-decoration:none;font-size:14px;font-weight:600;border-radius:8px;">Acceptera inbjudan</a>
    </p>
    <p style="margin:0 0 8px 0;font-size:12px;color:#64748B;">
      Inbjudan är giltig i {$ttlHours} timmar.
    </p>
    <p style="margin:0;font-size:12px;color:#94A3B8;word-break:break-all;">
      Fungerar inte knappen? Kopiera länken: {$safeUrl}
    </p>
  </div>
</body>
</html>
HTML;

        $this->send($toEmail, $subject, $textBody, $htmlBody);
    }

    public function send(string $toEmail, string $subject, string $textBody, string $htmlBody): void
    {
        $recipient = trim($toEmail);
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ogiltig mottagaradress för e-post.');
        }

        // Förhindra header injection
        $cleanSubject = str_replace(["\r", "\n"], ' ', trim($subject));
        $encodedSubject = '=?UTF-8?B?' . base64_encode($cleanSubject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $this->fromName)) . '?=';

        $boundary = 'b_' . bin2hex(random_bytes(16));
        $messageId = sprintf('<%s@%s>', bin2hex(random_bytes(12)), preg_replace('/[^a-zA-Z0-9.-]/', '', $this->host) ?: 'localhost');

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $encodedFromName . ' <' . $this->fromEmail . '>',
            'To: <' . $recipient . '>',
            'Subject: ' . $encodedSubject,
            'Message-ID: ' . $messageId,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $mimeParts = [
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($textBody), 76, "\r\n")),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n")),
            '--' . $boundary . '--',
        ];

        $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $mimeParts);
        // RFC 5321 dot-stuffing
        $rawMessage = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $rawMessage)) ?? $rawMessage;
        $rawMessage = str_replace("\n", "\r\n", $rawMessage);

        $transport = $this->encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $remote = sprintf('%s%s:%d', $transport, $this->host, $this->port);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, $this->timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException(sprintf('Kunde inte ansluta till SMTP-servern (%d: %s).', $errno, $errstr));
        }

        stream_set_timeout($socket, $this->timeoutSeconds);

        try {
            $this->expectCode($socket, [220]);

            $heloHost = parse_url((string) Config::get('app.url', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
            $this->command($socket, 'EHLO ' . $heloHost, [250]);

            if ($this->encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                $cryptoOk = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                if ($cryptoOk !== true) {
                    throw new RuntimeException('STARTTLS-förhandling med SMTP-servern misslyckades.');
                }
                $this->command($socket, 'EHLO ' . $heloHost, [250]);
            }

            if ($this->username !== '') {
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($this->username), [334]);
                $this->command($socket, base64_encode($this->password), [235]);
            }

            $this->command($socket, 'MAIL FROM:<' . $this->fromEmail . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);

            $this->writeRaw($socket, $rawMessage . "\r\n.\r\n");
            $this->expectCode($socket, [250]);

            $this->command($socket, 'QUIT', [221, 250]);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $expectedCodes
     */
    private function command($socket, string $cmd, array $expectedCodes): string
    {
        $this->writeRaw($socket, $cmd . "\r\n");
        return $this->expectCode($socket, $expectedCodes);
    }

    /**
     * @param resource $socket
     */
    private function writeRaw($socket, string $data): void
    {
        $written = fwrite($socket, $data);
        if ($written === false) {
            throw new RuntimeException('Skrivning till SMTP-anslutningen misslyckades.');
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $expectedCodes
     */
    private function expectCode($socket, array $expectedCodes): string
    {
        $response = '';
        $code = 0;

        while (($line = fgets($socket, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) >= 3 && ctype_digit(substr($line, 0, 3))) {
                $code = (int) substr($line, 0, 3);
            }
            // Sista svarsraden har mellanslag på position 3 (inte bindestreck)
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException(sprintf('Oväntat SMTP-svar (%d).', $code));
        }

        return $response;
    }
}
