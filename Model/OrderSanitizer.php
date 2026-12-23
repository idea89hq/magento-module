<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Model;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;

/**
 * PII-safe serializer for Magento order objects. The privacy model
 * keeps order data in the shopper's browser and the merchant's storefront,
 * but the JSON shape the controllers return still needs to be strictly
 * minimal — even an XSS / open-tab attacker reading the response should
 * only see what the customer is allowed to know about themselves.
 *
 * ALWAYS EXCLUDED:
 *   - customer_id
 *   - full email / billing_email / customer_email
 *   - billing or shipping addresses (any field)
 *   - payment information (method, last4, transaction IDs, …)
 *   - per-item prices, discounts, subtotals
 *   - admin comment history / internal notes
 *   - tax / shipping cost breakdowns
 *   - any field starting with `customer_` or `payment_`
 *
 * ALWAYS INCLUDED:
 *   - increment_id (the customer-visible order number)
 *   - placed_at (ISO 8601 UTC)
 *   - status (canonical, see mapStatus)
 *   - status_label (Magento's display string for this status)
 *   - total_formatted (single currency-aware string, no breakdown)
 *   - shipping method title
 *   - item titles + qty (no prices, no SKUs, no images)
 *   - tracking entries (carrier + number + URL) — only in detail mode
 */
class OrderSanitizer
{
    /**
     * Canonical statuses surfaced to the widget. Maps from Magento's
     * many internal status codes down to a small, UI-stable set so the
     * status pill has consistent colour semantics across merchants.
     */
    private const STATUS_MAP = [
        'pending'           => 'pending',
        'pending_payment'   => 'pending',
        'payment_review'    => 'holding',
        'holded'            => 'holding',
        'processing'        => 'processing',
        'fraud'             => 'holding',
        'complete'          => 'complete',
        'closed'            => 'refunded',
        'canceled'          => 'cancelled',
    ];

    public function __construct(
        private readonly TrackingUrlResolver $trackingUrlResolver,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly StaffProductLookup $staffProductLookup
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function sanitize(OrderInterface $order, bool $detail = false): array
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            /** @var OrderItemInterface $item */
            $items[] = [
                'name' => (string) $item->getName(),
                'qty' => (int) $item->getQtyOrdered(),
            ];
        }

        $createdAt = (string) $order->getCreatedAt();
        // Magento stores created_at in store timezone-stamped string format.
        // Force to ISO 8601 UTC so the widget doesn't need to guess.
        $placedAt = $createdAt !== ''
            ? gmdate('c', strtotime($createdAt))
            : null;

        $status = (string) $order->getStatus();

        $base = [
            'increment_id' => (string) $order->getIncrementId(),
            'placed_at' => $placedAt,
            'status' => self::mapStatus($status),
            'status_label' => (string) ($order->getStatusLabel() ?: ucfirst($status)),
            'total_formatted' => $this->formatTotal($order),
            'item_count' => count($items),
            'shipping_method' => (string) ($order->getShippingDescription() ?? ''),
        ];

        if (!$detail) {
            // List view — slim shape, no items, no tracking. Status colour
            // pill + identifier is enough for the picker UX.
            return $base;
        }

        // Detail view — add the line items + tracking blob, still no
        // prices, no SKUs, no addresses.
        $base['items'] = $items;
        $base['tracking'] = $this->extractTracking($order);
        return $base;
    }

    /**
     * Response shape for the team-member order view (GET /idea89/staff/order,
     * docs/live-chat/staff-order-endpoint.md). Separate from sanitize() on
     * purpose: the shopper widget depends on that output, and this one adds
     * SKUs, prices, history and the email/postcode match flags.
     *
     * Still never returned: email, names, addresses, postcode, phone, payment
     * data, customer account fields, comments (status history comments are
     * skipped; only the status and its date are read).
     *
     * @param ?string $emailHash sha256 hex of lowercase(trim(email)) the customer gave in chat
     * @param ?string $shipHash  sha256 hex of the normalised postcode the customer gave in chat
     * @return array<string, mixed>
     */
    public function sanitizeForStaff(
        OrderInterface $order,
        ?string $emailHash,
        ?string $shipHash,
        ?string $adminUrl
    ): array {
        $currency = (string) $order->getOrderCurrencyCode();
        $status = (string) $order->getStatus();
        $createdAt = (string) $order->getCreatedAt();

        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            /** @var OrderItemInterface $item */
            $productId = (int) $item->getProductId();
            $product = $this->staffProductLookup->find($productId);
            $qty = (float) $item->getQtyOrdered();
            $items[] = [
                'name' => (string) $item->getName(),
                'sku' => (string) $item->getSku(),
                'qty' => floor($qty) === $qty ? (int) $qty : $qty,
                'price_formatted' => $this->money($item->getPrice(), $currency),
                'row_total_formatted' => $this->money($item->getRowTotal(), $currency),
                'product_id' => $productId > 0 ? (string) $productId : null,
                'url' => $product['url'],
                'image' => $product['image'],
            ];
        }

        $discount = $order->getDiscountAmount();
        $discountFormatted = is_numeric($discount) && abs((float) $discount) > 0.00001
            ? $this->money(-abs((float) $discount), $currency)
            : null;

        return [
            'increment_id' => (string) $order->getIncrementId(),
            'status' => self::mapStatus($status),
            'status_label' => (string) ($order->getStatusLabel() ?: ucfirst($status)),
            'placed_at' => $createdAt !== '' ? gmdate('c', (int) strtotime($createdAt)) : null,
            'currency' => $currency,
            'subtotal_formatted' => $this->money($order->getSubtotal(), $currency),
            'shipping_formatted' => $this->money($order->getShippingAmount(), $currency),
            'discount_formatted' => $discountFormatted,
            'total_formatted' => $this->formatTotal($order),
            'shipping_method' => (string) ($order->getShippingDescription() ?? ''),
            'items' => $items,
            'tracking' => $this->extractTracking($order),
            'history' => $this->extractStatusHistory($order),
            'email_match' => $this->emailMatch($order, $emailHash),
            'ship_match' => $this->shipMatch($order, $shipHash),
            'admin_url' => $adminUrl,
        ];
    }

    /**
     * Status changes only, oldest first, at most 20. Comments are never read.
     *
     * @return array<int, array{status_label:string,at:?string}>
     */
    private function extractStatusHistory(OrderInterface $order): array
    {
        $rows = [];
        foreach ($order->getStatusHistories() ?? [] as $entry) {
            $code = (string) $entry->getStatus();
            if ($code === '') {
                continue;
            }
            $created = (string) $entry->getCreatedAt();
            $ts = $created !== '' ? (int) strtotime($created) : 0;
            $rows[] = ['code' => $code, 'ts' => $ts];
        }
        usort($rows, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

        $history = [];
        $previous = null;
        foreach ($rows as $row) {
            if ($row['code'] === $previous) {
                continue; // a comment on the same status, not a change
            }
            $previous = $row['code'];
            $history[] = [
                'status_label' => $this->statusLabel($order, $row['code']),
                'at' => $row['ts'] > 0 ? gmdate('c', $row['ts']) : null,
            ];
        }
        // Magento writes no history row for some changes (a shipment that
        // completes the order), so the list could stop short of where the
        // order is now. The current status closes it.
        $current = (string) $order->getStatus();
        if ($current !== '' && $current !== $previous) {
            $updated = (string) $order->getUpdatedAt();
            $ts = $updated !== '' ? (int) strtotime($updated) : 0;
            $history[] = [
                'status_label' => $this->statusLabel($order, $current),
                'at' => $ts > 0 ? gmdate('c', $ts) : null,
            ];
        }
        return array_slice($history, -20);
    }

    private function statusLabel(OrderInterface $order, string $code): string
    {
        if (method_exists($order, 'getConfig')) {
            $label = $order->getConfig()->getStatusLabel($code);
            if (is_string($label) && $label !== '') {
                return $label;
            }
        }
        return ucfirst(str_replace('_', ' ', $code));
    }

    private function emailMatch(OrderInterface $order, ?string $emailHash): string
    {
        if ($emailHash === null || $emailHash === '') {
            return 'not_given';
        }
        $actual = hash('sha256', strtolower(trim((string) $order->getCustomerEmail())));
        return hash_equals($actual, strtolower($emailHash)) ? 'yes' : 'no';
    }

    private function shipMatch(OrderInterface $order, ?string $shipHash): string
    {
        if ($shipHash === null || $shipHash === '') {
            return 'not_given';
        }
        $address = $order->getShippingAddress();
        if ($address === null) {
            return 'not_given';
        }
        $postcode = self::normalisePostcode((string) $address->getPostcode());
        if ($postcode === '') {
            return 'not_given';
        }
        return hash_equals(hash('sha256', $postcode), strtolower($shipHash)) ? 'yes' : 'no';
    }

    /**
     * Uppercase, everything but A-Z and 0-9 removed ("sw1a 1aa" -> "SW1A1AA").
     */
    public static function normalisePostcode(string $postcode): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($postcode));
    }

    private function money(mixed $amount, string $currency): string
    {
        if (!is_numeric($amount)) {
            return '';
        }
        return (string) $this->priceCurrency->format(
            (float) $amount,
            false,
            PriceCurrencyInterface::DEFAULT_PRECISION,
            null,
            $currency
        );
    }

    /**
     * @return array<int, array{carrier:string,carrier_title:string,number:string,url:?string}>
     */
    private function extractTracking(OrderInterface $order): array
    {
        $tracking = [];
        foreach ($order->getTracksCollection() as $track) {
            $carrier = (string) $track->getCarrierCode();
            $number = (string) $track->getTrackNumber();
            if ($number === '') {
                continue;
            }
            $explicitUrl = method_exists($track, 'getUrl')
                ? (string) $track->getUrl()
                : '';
            $tracking[] = [
                'carrier' => strtolower($carrier),
                'carrier_title' => (string) ($track->getTitle() ?: $carrier),
                'number' => $number,
                'url' => $explicitUrl !== ''
                    ? $explicitUrl
                    : $this->trackingUrlResolver->resolve($carrier, $number),
            ];
        }
        return $tracking;
    }

    private function formatTotal(OrderInterface $order): string
    {
        $grand = $order->getGrandTotal();
        if (!is_numeric($grand)) {
            return '';
        }
        // PriceCurrency formats with the order's currency code, locale-aware.
        return (string) $this->priceCurrency->format(
            (float) $grand,
            false, // no enclosing tags — plain text
            PriceCurrencyInterface::DEFAULT_PRECISION,
            null,
            (string) $order->getOrderCurrencyCode()
        );
    }

    /**
     * Map Magento's status code → one of the small set the widget
     * understands. Unknown → 'processing' so the UI always renders.
     */
    public static function mapStatus(string $code): string
    {
        $key = strtolower($code);
        return self::STATUS_MAP[$key] ?? 'processing';
    }
}
