# M12 — Inventory & Purchasing

**Phase:** 4 · **Depends on:** M01, M08 · **Tables:** inventory_items, stock_batches, stock_movements, purchases, purchase_items (suppliers via payees)

## Purpose
Know what supplies are on hand, what's expiring, and what to reorder.

## Features
- Items: SKU, name, category, unit, reorder level, track expiry. Built (M12-01): Stock → Stock (`inventory.view`; changes `inventory.manage` — inventory staff). `SaveItem`: name and code unique (code upper-cased, letters/numbers/dashes), category (consumables, materials, anaesthetic, medicine, instruments, PPE, sterilization, office, other), unit, reorder level, expiry tracking (can't be switched off while dated batches are in stock); stock is never typed in. List with search, category, "Running low (n)", on-hand in red when at/below the reorder level. Tables `stock_batches` (batch no., expiry, received, unit cost, cached qty) and `stock_movements` (type, ± qty, balance after, reason, visit, purchase, who, when) are in place for M12-02. Demo seeder: 12 generic supplies, no stock.
- Purchases from suppliers → receive stock into batches (batch no, expiry) → PV for payment.
- Stock movements: receive, use, adjust, expire, return — each with reason and user.
- Optional: record supplies used on a visit.
- Alerts: below reorder level; expiring within N days; expired.
- Stock count / adjustment screen.

## Business rules
- Stock never goes negative (block or require adjust permission).
- On-hand = Σ movements; cached value updated in same transaction.
- Use oldest-expiry batch first (FEFO) by default.

## Screens
Items list · Item detail (batches, movements) · Purchase form · Stock adjust · Alerts

## Acceptance criteria
- Receiving 10 units with expiry next month shows in "expiring soon" when within threshold.
