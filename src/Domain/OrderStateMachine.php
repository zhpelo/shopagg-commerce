<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Domain;

final class OrderStateMachine
{
    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_AWAITING_TRANSFER = 'awaiting_transfer';
    public const STATUS_PAID = 'paid';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REFUNDED = 'refunded';

    private const TRANSITIONS = [
        self::STATUS_PENDING_PAYMENT => [self::STATUS_PAID, self::STATUS_CANCELLED, self::STATUS_EXPIRED],
        self::STATUS_AWAITING_TRANSFER => [self::STATUS_PAID, self::STATUS_CANCELLED, self::STATUS_EXPIRED],
        self::STATUS_PAID => [self::STATUS_SHIPPED, self::STATUS_COMPLETED, self::STATUS_REFUNDED],
        self::STATUS_SHIPPED => [self::STATUS_COMPLETED, self::STATUS_REFUNDED],
        self::STATUS_COMPLETED => [self::STATUS_REFUNDED],
        self::STATUS_CANCELLED => [],
        self::STATUS_EXPIRED => [],
        self::STATUS_REFUNDED => [],
    ];

    public static function allStatuses(): array
    {
        return [
            self::STATUS_PENDING_PAYMENT => '待支付',
            self::STATUS_AWAITING_TRANSFER => '待确认转账',
            self::STATUS_PAID => '已付款（待发货）',
            self::STATUS_SHIPPED => '已发货',
            self::STATUS_COMPLETED => '已完成',
            self::STATUS_CANCELLED => '已取消',
            self::STATUS_EXPIRED => '已超时关闭',
            self::STATUS_REFUNDED => '已退款',
        ];
    }

    public static function label(string $status): string
    {
        return self::allStatuses()[$status] ?? $status;
    }

    public static function englishLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING_PAYMENT => 'Pending Payment',
            self::STATUS_AWAITING_TRANSFER => 'Awaiting Bank Transfer',
            self::STATUS_PAID => 'Paid',
            self::STATUS_SHIPPED => 'Shipped',
            self::STATUS_COMPLETED => 'Completed',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_EXPIRED => 'Expired',
            self::STATUS_REFUNDED => 'Refunded',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    public static function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function assertTransition(string $from, string $to): void
    {
        if (!self::canTransition($from, $to)) {
            throw new \DomainException(sprintf('订单状态不允许从 %s 流转到 %s', $from, $to));
        }
    }
}
