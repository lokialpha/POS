# Ace POS pilot checklist

The bundled setup is for one development computer. Use synthetic products and demo accounts for the checks below. Keep test receipts separate from real sales and confirm the branch and currency before each test.

## Receipt, scanner and drawer

1. Use a keyboard-mode scanner configured to append Enter. Focus **Search or scan**. Test a barcode with leading zeros, a repeated scan and an unknown code. Check the exact SKU and quantity before accepting payment. Closing the scanned sale's receipt returns focus to the search box when it is available.
2. In a receipt, select **Receipt paper**. The 58 mm option centers a 48 mm print area. The 80 mm option centers a 72 mm print area. The selection is stored per browser and origin. **Printer default** uses the browser layout. Choose the matching paper in the print dialog, use 100% scale, turn off headers and footers, and verify margins in preview. Select a roll length that fits the order. The driver controls feed and cut.
3. Print a short order and a multi-page order on each real device. Check long item names, totals, tender, change, receipt number, Myanmar and Thai glyphs, and the last printed line. Reprint the same receipt from history and verify there is still one sale. A canceled print does not cancel checkout.
4. The browser submits a print job only. It sends no drawer pulse and cannot confirm the physical drawer position. Check driver settings before connecting a drawer. A driver configured to open on every print can also open on reprints and non-cash receipts. If cash-only opening is required, establish a compatible integration and test it on the actual hardware before rollout.
5. Verify shift reconciliation with a 50,000 MMK opening float and a 5,500 MMK cash sale paid with 10,000. Give 4,500 change. Expected cash is 55,500. A short count requires a reason. Include manual cash movements once and exclude digital payments from the drawer count. Compare the saved shift to the actual contents.

## Multiple terminals and recovery

- In two separate cashier sessions on the same test branch, add the final unit of a product to both baskets. Submit together. Expect one success, one stock conflict, a single receipt and zero stock. On a conflict refresh stock and inspect sales before taking payment again.
- If a network response is lost, reconcile the original request before repeating payment. Simultaneous identical retries for one cashier must produce one sale and one cost entry.
- Finish offline sync on **each browser** before changing shift, switching currency, restarting service or cutting over. A server backup cannot contain an order still queued in a browser. Keep the browser profile intact until every queued order is reconciled.
- The automated concurrency tests use separate Laravel processes and real PostgreSQL locks. The browser suite uses a simulated keyboard scanner and fixture API. Physical printer, drawer, network loss on separate machines and recovery on the target equipment remain on-site checks.

## Deployment preparation

- Record a named operator, the approved environment, release commit, database, service versions and rollback point. Rehearse from a clean clone. Run the checks in [Local verification](LOCAL-POS.md#local-verification) with a separate disposable stack. Block rollout for unresolved duplicate transactions, missing costs, unreadable receipts or inconsistent balances.
- Plan a production web runtime, HTTPS origins and access restrictions. The supplied PHP development server, local file secrets, loopback URLs and HTTP cookies are for development. Review CORS, stateful session domains, secure cookies, frontend API URLs, private service networking and role-specific credentials together. Do not expose the local Compose ports as a multi-terminal deployment.
- Before a migration, pause sales, finish sync, close shifts and take a timestamped backup. Keep a second protected copy away from the register. Restore into a separate empty PostgreSQL instance with matching roles and compare migration history, stock values, sales, costs, outstanding balances and shifts. Store required service secrets separately.
- Validate API health, sign-in, permission boundaries, checkout, refunds, printing and end-of-day reconciliation in the approved environment. Monitor error rates and receipt counts during the pilot. Stop taking new payments on unexplained mismatches.
- For recovery, preserve the current database and any newer receipts first. Review code and schema compatibility. Phase 3 migrations are forward-only. Rehearse restoration and reconciliation before an authorized cutover. Never restore a snapshot over active trading data as a test.
