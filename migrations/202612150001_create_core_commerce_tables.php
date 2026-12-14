<?php
declare(strict_types=1);

use App\Plugins\PluginContext;
use App\Plugins\PluginSchema;

return new class {
    public function up(PluginSchema $schema, PluginContext $plugin): void
    {
        $schema->create('product_configs', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'product_id' => 'INTEGER NOT NULL UNIQUE',
            'sale_mode' => "TEXT NOT NULL DEFAULT 'inherit'",
            'unit_price_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'min_order_qty' => 'INTEGER NOT NULL DEFAULT 1',
            'max_order_qty' => 'INTEGER NOT NULL DEFAULT 0',
            'track_inventory' => 'INTEGER NOT NULL DEFAULT 0',
            'stock_qty' => 'INTEGER NOT NULL DEFAULT 0',
            'reserved_qty' => 'INTEGER NOT NULL DEFAULT 0',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'sale_mode' => ['sale_mode'],
        ]);

        $schema->create('sku_inventory', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'sku_id' => 'INTEGER NOT NULL UNIQUE',
            'product_id' => 'INTEGER NOT NULL',
            'stock_qty' => 'INTEGER NOT NULL DEFAULT 0',
            'reserved_qty' => 'INTEGER NOT NULL DEFAULT 0',
            'allow_backorder' => 'INTEGER NOT NULL DEFAULT 0',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'product_id' => ['product_id'],
        ]);

        $schema->create('carts', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'cart_token' => 'TEXT NOT NULL UNIQUE',
            'member_id' => 'INTEGER NULL',
            'currency' => "TEXT NOT NULL DEFAULT 'USD'",
            'expires_at' => 'TEXT NOT NULL',
            'created_at' => 'TEXT NOT NULL',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'member_id' => ['member_id'],
            'expires_at' => ['expires_at'],
        ]);

        $schema->create('cart_items', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'cart_id' => 'INTEGER NOT NULL',
            'line_key' => 'TEXT NOT NULL',
            'product_id' => 'INTEGER NOT NULL',
            'sku_id' => 'INTEGER NOT NULL DEFAULT 0',
            'quantity' => 'INTEGER NOT NULL DEFAULT 1',
            'options_json' => "TEXT NOT NULL DEFAULT '{}'",
            'created_at' => 'TEXT NOT NULL',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'cart_id' => ['cart_id'],
        ]);
        $schema->index('cart_items', 'cart_line_unique', ['cart_id', 'line_key'], true);

        $schema->create('orders', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_number' => 'TEXT NOT NULL UNIQUE',
            'access_token_hash' => 'TEXT NOT NULL',
            'member_id' => 'INTEGER NULL',
            'status' => "TEXT NOT NULL DEFAULT 'pending_payment'",
            'payment_method' => 'TEXT NOT NULL',
            'currency' => "TEXT NOT NULL DEFAULT 'USD'",
            'subtotal_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'shipping_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'discount_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'total_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'customer_name' => 'TEXT NOT NULL',
            'customer_email' => 'TEXT NOT NULL',
            'customer_phone' => "TEXT NOT NULL DEFAULT ''",
            'shipping_address_json' => "TEXT NOT NULL DEFAULT '{}'",
            'customer_note' => "TEXT NOT NULL DEFAULT ''",
            'inventory_state' => "TEXT NOT NULL DEFAULT 'none'",
            'expires_at' => 'TEXT NULL',
            'paid_at' => 'TEXT NULL',
            'shipped_at' => 'TEXT NULL',
            'completed_at' => 'TEXT NULL',
            'created_at' => 'TEXT NOT NULL',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'status' => ['status'],
            'customer_email' => ['customer_email'],
            'member_id' => ['member_id'],
            'expires_at' => ['expires_at'],
        ]);

        $schema->create('order_items', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_id' => 'INTEGER NOT NULL',
            'product_id' => 'INTEGER NOT NULL',
            'sku_id' => 'INTEGER NOT NULL DEFAULT 0',
            'title_snapshot' => 'TEXT NOT NULL',
            'sku_name_snapshot' => "TEXT NOT NULL DEFAULT ''",
            'image_snapshot' => "TEXT NOT NULL DEFAULT ''",
            'unit_price_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'quantity' => 'INTEGER NOT NULL DEFAULT 1',
            'line_total_minor' => 'INTEGER NOT NULL DEFAULT 0',
        ], [
            'order_id' => ['order_id'],
        ]);

        $schema->create('payment_attempts', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_id' => 'INTEGER NOT NULL',
            'gateway' => 'TEXT NOT NULL',
            'idempotency_key' => 'TEXT NOT NULL UNIQUE',
            'transaction_id' => 'TEXT NULL',
            'amount_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'currency' => "TEXT NOT NULL DEFAULT 'USD'",
            'status' => "TEXT NOT NULL DEFAULT 'pending'",
            'raw_payload_json' => "TEXT NOT NULL DEFAULT '{}'",
            'created_at' => 'TEXT NOT NULL',
            'updated_at' => 'TEXT NOT NULL',
        ], [
            'order_id' => ['order_id'],
            'gateway_tx' => ['gateway', 'transaction_id'],
        ]);

        $schema->create('order_shipments', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_id' => 'INTEGER NOT NULL',
            'carrier' => 'TEXT NOT NULL',
            'tracking_number' => 'TEXT NOT NULL',
            'tracking_url' => "TEXT NOT NULL DEFAULT ''",
            'note' => "TEXT NOT NULL DEFAULT ''",
            'shipped_at' => 'TEXT NOT NULL',
        ], [
            'order_id' => ['order_id'],
        ]);

        $schema->create('order_events', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_id' => 'INTEGER NOT NULL',
            'event_type' => 'TEXT NOT NULL',
            'actor_type' => "TEXT NOT NULL DEFAULT 'system'",
            'actor_id' => "TEXT NOT NULL DEFAULT ''",
            'message' => 'TEXT NOT NULL',
            'context_json' => "TEXT NOT NULL DEFAULT '{}'",
            'created_at' => 'TEXT NOT NULL',
        ], [
            'order_id' => ['order_id'],
        ]);

        $schema->create('mail_outbox', [
            'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'order_id' => 'INTEGER NULL',
            'template_key' => 'TEXT NOT NULL',
            'recipient_email' => 'TEXT NOT NULL',
            'subject' => 'TEXT NOT NULL',
            'body_html' => 'TEXT NOT NULL',
            'status' => "TEXT NOT NULL DEFAULT 'pending'",
            'attempts' => 'INTEGER NOT NULL DEFAULT 0',
            'last_error' => "TEXT NOT NULL DEFAULT ''",
            'next_retry_at' => 'TEXT NULL',
            'sent_at' => 'TEXT NULL',
            'created_at' => 'TEXT NOT NULL',
        ], [
            'status_retry' => ['status', 'next_retry_at'],
            'order_id' => ['order_id'],
        ]);
    }
};
