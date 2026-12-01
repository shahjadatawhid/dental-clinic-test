# M12 — Inventory & Purchasing

**Phase:** 4 · **Depends on:** M01, M08 · **Tables:** inventory_items, stock_batches, stock_movements, purchases, purchase_items (suppliers via payees)

## Purpose
Know what supplies are on hand, what's expiring, and what to reorder.

## Features
- Items: SKU, name, category, unit, reorder level, track expiry. Built (M12-01): Stock → Stock (`inventory.view`; changes `inventory.manage` — inventory staff). `SaveItem`: name and code unique (code upper-cased, letters/numbers/dashes), category (consumables, materials, anaesthetic, medicine, instruments, PPE, sterilization, office, other), unit, reorder level, expiry tracking (can't be switched off while dated batches are in stock); stock is never typed in. List with search, category, "Running low (n)", on-hand in red when at/below the reorder level. Tables `stock_batches` (batch no., expiry, received, unit cost, cached qty) and `stock_movements` (type, ± qty, balance after, reason, visit, purchase, who, when) are in place for M12-02. Demo seeder: 12 generic supplies, no stock.
- Purchases from suppliers → receive stock into batches (batch no, expiry) → PV for payment. Built (M12-03): Stock → Purchases (`inventory.view`; entering needs `inventory.manage` + `inventory.adjust`). `Purchases::record`: supplier (payee; a new supplier can be added from the form as a "Supplier" payee), supplier bill no. (unique per supplier), date (not future), lines (item, qty, price each, batch no., expiry); empty rows are skipped. One transaction: number PO-YYYY-NNNNN, each line received through `StockMovements::receive` (expiry rules, locking, `purchase_id` on the movement) into its own batch, then a draft PV (category "Purchases", payee = supplier, chosen method, TrxID later) for the total — the accountant approves and pays it as usual. Any bad line saves nothing; its error shows on that line. If the voucher is voided, "Write a new voucher" makes a fresh draft (refused while a live voucher exists). Tables `purchases`, `purchase_items`; FK on `stock_movements.purchase_id`. Wrong quantities after saving are corrected with a stock adjustment.
- Stock movements: receive, use, adjust, expire, return — each with reason and user. Built (M12-02): `StockMovements` (`inventory.adjust`) — `receive` makes a batch (expiry required when the item tracks it; not in the future; optional batch no. and unit cost), `use` takes oldest expiry first and skips expired batches ("Only 2 cartridge left (the rest has expired)"), `adjust` ± needs a reason (minus takes FEFO incl. expired; plus goes to the newest batch or a new one), `expire` writes off what is left of a batch (a reason is needed if it hasn't expired). Item row locked, then its batches; batch and item cached qty and `balance_after` written in the same transaction; inactive items refused. Stock modal on the items page: Receive / Use / Adjust / History, batches with expiry and "Write off" for expired ones, last 15 movements; the manager sees History only. Proven: two processes each taking 6 of 10 at once → one succeeds, the other gets "Only 4 box left", 4 remain (tests/Concurrency/StockConcurrencyTest).
- Optional: record supplies used on a visit.
- Alerts: below reorder level; expiring within N days; expired.
- Stock count / adjustment screen. Built (M12-04): Stock → Stock count (`inventory.adjust`). Every active item with what the system shows and a "Counted" box (category filter); the difference shows as you type ("matches", +2, −3). `StockCount::apply` takes one reason for the whole count (default "Stock count <date>"), skips blanks and matches, and turns each difference into a `StockMovements::adjust` (minus takes from any batch, expired included — the count is what is physically there). All or nothing: one bad count saves none. The result lists each item "10 box → 8 box". Single-item corrections stay in the item's stock modal.

## Business rules
- Stock never goes negative (block or require adjust permission).
- On-hand = Σ movements; cached value updated in same transaction.
- Use oldest-expiry batch first (FEFO) by default.

## Screens
Items list · Item detail (batches, movements) · Purchase form · Stock adjust · Alerts

## Acceptance criteria
- Receiving 10 units with expiry next month shows in "expiring soon" when within threshold.
