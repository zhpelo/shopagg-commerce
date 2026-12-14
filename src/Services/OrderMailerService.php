<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

use App\Plugins\Contracts\NotificationChannelInterface;
use App\Plugins\DTO\NotificationMessage;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Jobs\DispatchMailOutboxJob;

final class OrderMailerService
{
    private const MAX_ATTEMPTS = 3;
    private const BACKOFF_SECONDS = [60, 300, 1800];

    public function __construct(private PluginContext $plugin) {}

    public function enqueueOrderCreated(array $order, array $items, string $plainAccessToken): void
    {
        if (!$this->isMailEnabled()) {
            return;
        }
        $siteName = Support::siteName();
        $orderNumber = (string)$order['order_number'];
        $trackUrl = rtrim($this->plugin->urls()->base(), '/') . url('/orders/' . rawurlencode($orderNumber) . '?token=' . rawurlencode($plainAccessToken));
        $bankInstructions = ($order['payment_method'] ?? '') === 'bank_transfer'
            ? (string)$this->plugin->settings()->get('bank_transfer_instructions', '')
            : '';

        $body = $this->renderEmailShell(
            "Order Confirmation — #{$orderNumber}",
            "<p>Hi " . h((string)$order['customer_name']) . ",</p>"
            . "<p>Thank you for your order with <strong>" . h($siteName) . "</strong>. Your order number is <strong>#" . h($orderNumber) . "</strong>.</p>"
            . $this->renderItemsTableHtml($items, (string)$order['currency'], (int)$order['total_minor'])
            . ($bankInstructions !== '' ? '<div style="margin:16px 0;padding:12px 16px;background:#eef2ff;border-radius:8px;"><strong>Bank Transfer Instructions:</strong><br>' . nl2br(h($bankInstructions)) . '</div>' : '')
            . '<p style="margin-top:20px;"><a href="' . h($trackUrl) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;">View Order & Status</a></p>'
        );

        $this->enqueue((int)$order['id'], 'order_created', (string)$order['customer_email'], "[{$siteName}] Order Confirmation #{$orderNumber}", $body);
    }

    public function enqueuePaymentConfirmation(array $order, array $items, ?string $transactionId = null): void
    {
        if (!$this->isMailEnabled()) {
            return;
        }
        $siteName = Support::siteName();
        $orderNumber = (string)$order['order_number'];
        $txHtml = $transactionId ? '<p>Transaction Reference: <code>' . h($transactionId) . '</code></p>' : '';

        $body = $this->renderEmailShell(
            "Payment Received — #{$orderNumber}",
            "<p>Hi " . h((string)$order['customer_name']) . ",</p>"
            . "<p>We have received your payment for order <strong>#" . h($orderNumber) . "</strong>. Our team is now preparing your shipment.</p>"
            . $txHtml
            . $this->renderItemsTableHtml($items, (string)$order['currency'], (int)$order['total_minor'])
        );

        $this->enqueue((int)$order['id'], 'payment_confirmed', (string)$order['customer_email'], "[{$siteName}] Payment Receipt #{$orderNumber}", $body);
    }

    public function enqueueShipmentNotice(array $order, array $items, array $shipment): void
    {
        if (!$this->isMailEnabled()) {
            return;
        }
        $siteName = Support::siteName();
        $orderNumber = (string)$order['order_number'];
        $carrier = (string)($shipment['carrier'] ?? '');
        $trackingNumber = (string)($shipment['tracking_number'] ?? '');
        $trackingUrl = (string)($shipment['tracking_url'] ?? '');

        $trackBtn = $trackingUrl !== ''
            ? '<p style="margin-top:16px;"><a href="' . h($trackingUrl) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;">Track Shipment</a></p>'
            : '';

        $body = $this->renderEmailShell(
            "Your Order Has Shipped — #{$orderNumber}",
            "<p>Hi " . h((string)$order['customer_name']) . ",</p>"
            . "<p>Good news! Your order <strong>#" . h($orderNumber) . "</strong> has been shipped.</p>"
            . '<div style="margin:14px 0;padding:12px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
            . '<strong>Carrier:</strong> ' . h($carrier) . '<br>'
            . '<strong>Tracking Number:</strong> <code>' . h($trackingNumber) . '</code>'
            . '</div>'
            . $trackBtn
            . $this->renderItemsTableHtml($items, (string)$order['currency'], (int)$order['total_minor'])
        );

        $this->enqueue((int)$order['id'], 'order_shipped', (string)$order['customer_email'], "[{$siteName}] Order Shipped #{$orderNumber}", $body);
    }

    public function enqueueMerchantAlert(array $order, array $items, string $stage): void
    {
        if (!$this->isMailEnabled()) {
            return;
        }
        $raw = trim((string)$this->plugin->settings()->get('merchant_notify_emails', ''));
        if ($raw === '') {
            return;
        }
        $recipients = array_filter(array_map('trim', explode(',', $raw)), static fn(string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false);
        if (empty($recipients)) {
            return;
        }

        $orderNumber = (string)$order['order_number'];
        $title = $stage === 'paid' ? "订单已收款提醒：{$orderNumber}" : "新零售订单提醒：{$orderNumber}";
        $adminUrl = rtrim($this->plugin->urls()->base(), '/') . url('/shopagg-commerce/orders/' . rawurlencode($orderNumber));

        $body = $this->renderEmailShell(
            $title,
            "<p>客户：<strong>" . h((string)$order['customer_name']) . "</strong>（" . h((string)$order['customer_email']) . "）</p>"
            . "<p>支付方式：" . h((string)$order['payment_method']) . " · 金额：<strong>" . h(Support::formatMoney((int)$order['total_minor'], (string)$order['currency'])) . "</strong></p>"
            . $this->renderItemsTableHtml($items, (string)$order['currency'], (int)$order['total_minor'])
            . '<p style="margin-top:16px;"><a href="' . h($adminUrl) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;">前往后台处理订单</a></p>'
        );

        foreach ($recipients as $email) {
            $this->enqueue((int)$order['id'], 'merchant_' . $stage, $email, $title, $body);
        }
    }

    public function enqueue(?int $orderId, string $templateKey, string $recipientEmail, string $subject, string $bodyHtml): int
    {
        $table = $this->plugin->database()->table('mail_outbox');
        $now = Support::nowIso();
        $stmt = $this->plugin->database()->prepare(
            "INSERT INTO {$table} (order_id, template_key, recipient_email, subject, body_html, status, attempts, last_error, next_retry_at, created_at)
             VALUES (:oid, :tpl, :to, :sub, :body, 'pending', 0, '', :now, :now)"
        );
        $stmt->bindValue(':oid', $orderId, $orderId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':tpl', $templateKey, SQLITE3_TEXT);
        $stmt->bindValue(':to', trim($recipientEmail), SQLITE3_TEXT);
        $stmt->bindValue(':sub', $subject, SQLITE3_TEXT);
        $stmt->bindValue(':body', $bodyHtml, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->execute();

        $id = $this->plugin->database()->lastInsertId();
        $this->plugin->jobs()->dispatch('dispatch_mail_outbox', DispatchMailOutboxJob::class . '@handle', ['trigger_id' => $id], 'mail_' . $id);
        return $id;
    }

    public function deliverOutboxRecord(int $outboxId): bool
    {
        $table = $this->plugin->database()->table('mail_outbox');
        $row = $this->plugin->database()->fetchOne("SELECT * FROM {$table} WHERE id = :id", [':id' => $outboxId]);
        if ($row === null) {
            return false;
        }

        $attempts = (int)$row['attempts'] + 1;
        $now = Support::nowIso();

        try {
            $this->deliverRaw((string)$row['recipient_email'], (string)$row['subject'], (string)$row['body_html'], [
                'order_id' => $row['order_id'],
                'template_key' => $row['template_key'],
            ]);
            $u = $this->plugin->database()->prepare(
                "UPDATE {$table} SET status = 'sent', attempts = :att, last_error = '', sent_at = :now, next_retry_at = NULL WHERE id = :id"
            );
            $u->bindValue(':att', $attempts, SQLITE3_INTEGER);
            $u->bindValue(':now', $now, SQLITE3_TEXT);
            $u->bindValue(':id', $outboxId, SQLITE3_INTEGER);
            $u->execute();
            return true;
        } catch (\Throwable $e) {
            $isFinal = $attempts >= self::MAX_ATTEMPTS;
            $delay = self::BACKOFF_SECONDS[min($attempts - 1, count(self::BACKOFF_SECONDS) - 1)];
            $nextRetry = $isFinal ? null : gmdate('c', time() + $delay);
            $u = $this->plugin->database()->prepare(
                "UPDATE {$table} SET status = :st, attempts = :att, last_error = :err, next_retry_at = :nr WHERE id = :id"
            );
            $u->bindValue(':st', $isFinal ? 'failed' : 'pending', SQLITE3_TEXT);
            $u->bindValue(':att', $attempts, SQLITE3_INTEGER);
            $u->bindValue(':err', $e->getMessage(), SQLITE3_TEXT);
            $u->bindValue(':nr', $nextRetry, $nextRetry === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $u->bindValue(':id', $outboxId, SQLITE3_INTEGER);
            $u->execute();
            return false;
        }
    }

    public function sendTestEmail(string $toEmail): void
    {
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('请输入有效的测试收件邮箱');
        }
        $siteName = Support::siteName();
        $body = $this->renderEmailShell(
            'SHOPAGG 零售电商 SMTP 测试邮件',
            '<p>这是一封来自 <strong>' . h($siteName) . '</strong> 的测试邮件。收到此邮件说明订单通知邮件配置已正常工作。</p>'
        );
        $this->deliverRaw($toEmail, "[{$siteName}] 订单邮件配置测试", $body, ['test' => true]);
    }

    public function listLogs(?int $orderId = null, int $limit = 50): array
    {
        $table = $this->plugin->database()->table('mail_outbox');
        if ($orderId !== null) {
            return $this->plugin->database()->fetchAll(
                "SELECT * FROM {$table} WHERE order_id = :oid ORDER BY id DESC LIMIT " . max(1, $limit),
                [':oid' => $orderId]
            );
        }
        return $this->plugin->database()->fetchAll("SELECT * FROM {$table} ORDER BY id DESC LIMIT " . max(1, $limit));
    }

    private function deliverRaw(string $toEmail, string $subject, string $htmlBody, array $data = []): void
    {
        foreach ($this->plugin->services()->all('notification.channel') as $channel) {
            if ($channel instanceof NotificationChannelInterface) {
                $channel->send(new NotificationMessage($toEmail, $subject, $htmlBody, $data));
                return;
            }
        }

        (new SmtpClient())->send([
            'host' => $this->plugin->settings()->get('smtp_host', ''),
            'port' => $this->plugin->settings()->get('smtp_port', 587),
            'encryption' => $this->plugin->settings()->get('smtp_encryption', 'tls'),
            'username' => $this->plugin->settings()->get('smtp_username', ''),
            'password' => $this->plugin->settings()->get('smtp_password', ''),
            'from_email' => $this->plugin->settings()->get('mail_from_email', ''),
            'from_name' => $this->plugin->settings()->get('mail_from_name', Support::siteName()),
        ], $toEmail, $subject, $htmlBody);
    }

    private function isMailEnabled(): bool
    {
        return (bool)$this->plugin->settings()->get('mail_enabled', true);
    }

    private function renderItemsTableHtml(array $items, string $currency, int $totalMinor): string
    {
        $rows = '';
        foreach ($items as $it) {
            $sku = !empty($it['sku_name_snapshot']) ? ' (' . h((string)$it['sku_name_snapshot']) . ')' : '';
            $rows .= '<tr>'
                . '<td style="padding:8px 0;border-bottom:1px solid #e2e8f0;">' . h((string)$it['title_snapshot']) . $sku . '</td>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;text-align:center;">' . (int)$it['quantity'] . '</td>'
                . '<td style="padding:8px 0;border-bottom:1px solid #e2e8f0;text-align:right;">' . h(Support::formatMoney((int)$it['line_total_minor'], $currency)) . '</td>'
                . '</tr>';
        }
        return '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">'
            . '<thead><tr style="color:#64748b;text-align:left;"><th style="padding-bottom:6px;border-bottom:2px solid #e2e8f0;">Item</th><th style="padding-bottom:6px;border-bottom:2px solid #e2e8f0;text-align:center;">Qty</th><th style="padding-bottom:6px;border-bottom:2px solid #e2e8f0;text-align:right;">Amount</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '<tfoot><tr><td colspan="2" style="padding-top:10px;font-weight:700;">Total</td><td style="padding-top:10px;font-weight:700;text-align:right;">' . h(Support::formatMoney($totalMinor, $currency)) . '</td></tr></tfoot>'
            . '</table>';
    }

    private function renderEmailShell(string $heading, string $contentHtml): string
    {
        return '<!doctype html><html><body style="margin:0;padding:24px;background:#f8fafc;font-family:system-ui,-apple-system,sans-serif;color:#0f172a;">'
            . '<div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;">'
            . '<h2 style="margin:0 0 16px;font-size:20px;color:#0f172a;">' . h($heading) . '</h2>'
            . '<div style="font-size:14px;line-height:1.65;color:#334155;">' . $contentHtml . '</div>'
            . '</div></body></html>';
    }
}
