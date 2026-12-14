<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

/**
 * 零依赖纯 PHP SMTP 客户端（支持 STARTTLS / SSL / AUTH LOGIN）。
 */
final class SmtpClient
{
    public function send(array $config, string $toEmail, string $subject, string $htmlBody): void
    {
        $host = trim((string)($config['host'] ?? ''));
        $port = max(1, (int)($config['port'] ?? 587));
        $encryption = strtolower(trim((string)($config['encryption'] ?? 'tls')));
        $username = trim((string)($config['username'] ?? ''));
        $password = (string)($config['password'] ?? '');
        $fromEmail = trim((string)($config['from_email'] ?? $username));
        $fromName = trim((string)($config['from_name'] ?? 'SHOPAGG Store'));

        if ($host === '' || $fromEmail === '') {
            throw new \RuntimeException('SMTP 未配置：请在插件设置中填写 SMTP 服务器与发件人邮箱');
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new \RuntimeException("无法连接 SMTP 服务器 {$host}:{$port}（{$errstr}）");
        }
        stream_set_timeout($socket, 10);

        try {
            $this->expect($socket, [220]);
            $this->command($socket, 'EHLO shopagg.local', [250]);

            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('SMTP STARTTLS 握手失败');
                }
                $this->command($socket, 'EHLO shopagg.local', [250]);
            }

            if ($username !== '') {
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($username), [334]);
                $this->command($socket, base64_encode($password), [235]);
            }

            $this->command($socket, 'MAIL FROM:<' . $this->sanitizeAddress($fromEmail) . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $this->sanitizeAddress($toEmail) . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $encodedFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $this->sanitizeAddress($fromEmail) . '>';
            $headers = [
                'Date: ' . gmdate('r'),
                'From: ' . $encodedFrom,
                'To: <' . $this->sanitizeAddress($toEmail) . '>',
                'Subject: ' . $encodedSubject,
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];

            $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.\r\n";
            fwrite($socket, $payload);
            $this->expect($socket, [250]);
            $this->command($socket, 'QUIT', [221, 250]);
        } finally {
            @fclose($socket);
        }
    }

    private function command($socket, string $line, array $expectedCodes): string
    {
        fwrite($socket, $line . "\r\n");
        return $this->expect($socket, $expectedCodes);
    }

    private function expect($socket, array $expectedCodes): string
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new \RuntimeException('SMTP 错误响应：' . trim($response));
        }
        return $response;
    }

    private function sanitizeAddress(string $email): string
    {
        return str_replace(["\r", "\n", '<', '>'], '', trim($email));
    }
}
