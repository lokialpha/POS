# Ace POS on this Mac

This checkout contains the legacy Laravel application at the project root and the active POS workspace in `api/`, `frontend/`, `packages/` and `infra/`. Use the commands below from the repository root.

## Start the configured workspace

Start Docker Desktop, then run the following command. Leave the terminal open for the web servers.

```sh
sh scripts/start-local.sh
```

| App | Local URL | Demo email |
| --- | --- | --- |
| Business owner | http://127.0.0.1:3101 | owner@ace.test |
| Store team | http://127.0.0.1:3101 | cashier@ace.test |
| Platform console | http://127.0.0.1:3100 | admin@ace.test |

Use the numeric loopback address for both sites. The local tenant API listens on 18080 and the platform API on 18081. Cookie and browser origin settings are scoped to these addresses. The demo credentials are stored separately from this repository.

Cashiers can select a branch, search or scan barcodes with a keyboard scanner followed by Enter, adjust the cart, record cash, QR or bank transfers in the selected currency and print receipts. My sales searches the signed-in cashier's transactions for the selected branch. Sales searches the branch history for authorized managers, owners and platform administrators. Enter the receipt number (with or without #), customer name or payment reference. Both filter dates are inclusive in Bangkok time. Use Previous and Next to browse 25 receipts at a time, then open a receipt to reprint it. The offline fallback only shows recent receipts already loaded on this register.

Administrators can add products, edit stock and prices, rename branches and enable or disable existing branch memberships. The dashboard shows branch sales since midnight in Bangkok and flags inventory at five units or less. Use Refresh to load changes from other terminals. The owner sees the Business dashboard after signing in on the store site. An owner can create branches under Stores and manage existing branch memberships. Managers can edit products and read sales for their branch. Warehouse staff can count stock and see movements. Cashiers and legacy staff can sell and view their own sales. Platform administrators retain their existing cross-store functions.

Stock history starts with the balances at migration time. The latest 100 events show the operator, before and after counts and reason. Earlier manual edits cannot be reconstructed.

After a lost checkout response, use the same browser, account and branch. Opening the register checks the saved reference against the server. Retry same sale reuses the payment details and reference. Do not collect cash again. Clearing site data removes this local recovery information. External payment integrations require a provider.

## Cashier workspace

Use **All products**, **Favorites** or the category shortcuts. **Categories** opens every folder with its product count. Search looks across folders. A barcode followed by Enter adds an item. The first 48 matches load together. Choose **Show more products** for the next 48. The star saves up to eight favorites per cashier and branch in this browser.

On phones, tap **View cart** to adjust quantities or take payment. Each cash shortcut adds a note to the amount received in the branch currency. **Exact cash** replaces that amount with the total. **Reset** clears only the amount received. Check the remaining balance or change before completing the sale.

**Hold sale** keeps up to 20 unpaid carts per cashier and branch in this browser. It stores item IDs, quantities, prices, currency, the discount and selected customer and promotion IDs. It clears the cash entry after confirmation. Clear any transfer reference before putting a sale on hold. Held carts reserve no stock and create no receipts. They are separate from offline sales and interrupted payments. Clearing site data deletes them.

To resume, return to the same account, branch and browser with an empty cart and an online register. Open **Held sales** and choose **Resume sale**. The register checks current prices, stock, currency, customer and promotion. A failed check leaves the cart on hold. On success it becomes the open cart and leaves the list. Re-enter payment details and reselect credit if needed. Hold it again to keep it after closing the page. Discard only when the held cart is no longer needed.

## Offline cash sales

Open the register while connected. During an outage, choose Work offline and keep the tab open. Record fully paid walk-in cash sales with Save cash sale locally. Local checkout uses the last loaded products and prices and reserves quantities already in this browser's queue. The queue is stored per cashier and branch, with up to 100 unsynced sales. Closing the tab preserves the queue, and reopening the register requires connectivity and sign-in. Clearing browser data removes the local queue.

Once the server is reachable, empty any unsaved cart and use Sync sales. Synced sales use the server's processing date and appear in Sales. The queue shows when each sale was saved. If sync stops on a conflict, review that sale with the store manager. Retry after resolving the conflict, or mark the cash refunded only after paying the customer back. The cashier can continue cash-only operation while the queue is pending. Offline activity supports a single terminal's cached stock; other terminals can sell the same products while it is disconnected.

After a partial sync or a stock change in another tab for the same cashier, the register may request a refresh. Refresh the register while connected before accepting another sale. This reloads stock and preserves unsynced sales. If the connection drops again, keep the register open until refresh or sync succeeds.

## Recording payments

- Cash supports change and customer credit. For QR or Bank transfer, collect the full amount externally. Check the incoming payment and currency in the merchant account, enter the provider reference, then tick the receipt confirmation. Changing the basket, promotion, customer, method or reference requires confirmation again.
- QR and bank transfers share one case-insensitive reference per branch, including returned sales. Use letters, digits, periods, underscores, slashes or hyphens, up to 80 characters. A failed request does not prove the transfer failed. Check Sales and the payment provider before repeating a payment.
- Ace POS records payment details only. It does not generate payment QR codes, verify deposits through bank APIs or move money. The Sales breakdown shows today's non-returned sales in Bangkok time, grouped by currency and tender. It excludes change and shows credit at checkout separately from later collections.

## Receipt printers and scanners

Select **Receipt paper** on a paid receipt to use the printer default or a 58 mm or 80 mm roll. Match the roll size in the print dialog. The selection is saved on this browser. A keyboard scanner should send Enter after the barcode. The browser does not directly open a cash drawer. See the [pilot checklist](PILOT.md) for hardware tests, multi-terminal checkout and deployment preparation.

## Barcode labels

Open Labels from the management or warehouse dashboard. Search products and set quantities up to 300 labels per batch. The preview uses Code 128 and preserves the stored barcode, including leading zeros. Prices can be hidden. Use actual size (100%), turn off print headers and footers, then test one label before a large run. A4 uses 60 × 35 mm labels on plain paper. For rolls, match the selected 50 × 30 mm or 80 × 40 mm size in the printer driver. If the barcode does not fit, choose wider paper or a shorter product identifier.

## Owner workflows

- **Overview** shows daily net sales or estimated profit for the last seven Bangkok dates including today. Select a bar to inspect a day. Reports use separate currencies and deduct refunds on their return date. Missing costs leave the affected profit estimates and the weekly profit total blank. The Sales today card tracks today's receipts after returns against those receipts.
- **Top products** ranks up to four products by units remaining after returns on the latest 100 branch receipts across currencies. This sample can span a different period from the seven-day chart. Choose **Refresh** for a new snapshot.
- Select a branch, open Staff and choose Add staff. Create a cashier, manager or warehouse account with a unique email and a temporary password. Share the temporary password privately. The employee must replace it before opening the register.
- Use Password in the top bar to change your own password. Confirm your current email and password. Sign in again after saving. Owners can also reset credentials for staff with one branch membership. Email recovery is unavailable.
- Open Settings to customize future receipts with the shop name, phone, address, footer and a PNG or JPEG logo. Earlier sales with no saved profile use the current branch label.
- Prices and cash use whole kyat for MMK and two decimal places for THB and USD. A currency switch requires entering all branch prices again. Finish pending checkouts first, then refresh other terminals. Daily revenue is grouped by currency. The API uses integer minor units.

## Receiving stock

Owners and managers can add or edit suppliers in the selected branch under Suppliers. Clear Available for purchases to retire a supplier without removing its history. Use Purchases to receive up to 100 different products per invoice. Enter the supplier invoice number, quantities and unit costs in the current branch currency. Use a unique reference per supplier even when no paper invoice is issued.

Confirm stock in immediately adds the quantities to inventory, records stock movements and saves the purchase without changing selling prices. If the response is lost, refresh and check Recent purchases before retrying with the same supplier and invoice number. The latest 100 invoices show original costs and supplier names. Enter only the outstanding amount in Unpaid to supplier. Zero indicates full settlement. Purchases recorded before this feature have no initial unpaid balance.

## Stock value and transfers

- Owners and managers can open **Stock value** and select **Set cost** for a product with stock but no valuation. Check the quantity and enter the opening cost per unit for the entire balance. Confirm carefully. This form only accepts unpriced balances.
- Receiving into empty stock establishes the cost. Later purchases add their invoice cost to the remaining stock value. The weighted average is this total divided by the new quantity. A count correction scales a known value at the current average. Currency changes clear valuations. Mixed stock with missing costs stays unpriced until an opening cost is entered.
- Owners can use **Stock transfer** on a priced product. Choose an active branch of the same shop with the same currency and matching product barcode. Price any unvalued stock there first. Enter the quantity and reason. Confirmation moves the units and their share of carrying value together. Check Recent transfers before repeating a request.

## Supplier returns

Open **Purchases**, select a recent invoice in the current branch currency and use **Return to supplier**. Enter one product, quantity and reason at a time. The quantity must be available on hand and on the original invoice after earlier returns. The original unit price reduces the unpaid invoice balance first. Verify any excess refund received from the supplier before recording it. Ace POS records the refund without moving money.

The return normally reverses the invoice value. When it empties stock or that value would exhaust the value of remaining units, the report shows the difference between the credit and the released stock value as **Supplier return variance**. Day closing lists supplier refunds separately from checkout cash.

## Cashier shifts

- Shifts are optional. In **Shifts**, cashiers can enter opening cash and later close their own shift at the current branch. Checkout remains available without an open shift. Only orders posted during that shift belong to it. Offline orders post at sync time. Finish pending sales and sync before changing shifts.
- Expected cash equals opening cash plus cash collected at checkout after change plus a signed manual adjustment. Digital payments are separate. Include other physical cash movements such as cash refunds or collections in the adjustment. Count the drawer and explain any adjustment or discrepancy before confirming. Review the refreshed totals if a new order was posted.
- Owners and managers can review branch shift history. Close all open shifts before changing the branch currency. Day closing remains a separate branch report.

## Customers, balances and returns

- Owners and managers maintain the customer list and promotions per branch. Disable a customer to prevent new credit sales while keeping existing balances. Promotion percentages apply to the whole basket, rounded half up to the currency unit used by the API. Select one promotion at checkout.
- At checkout choose a customer, check Allow unpaid balance, enter cash received (including an explicit 0 for full credit), then confirm the charge. Walk-in sales require full payment. Credit is available only in Cash mode.
- In Balances choose Customers to collect or Suppliers to pay. Expand an invoice, enter a positive amount up to the balance and confirm. The original receipt retains the payment at sale. Refresh before retrying after a connection interruption. The activity panel shows the most recent 100 entries.
- Under Sales, open a receipt and choose Return items. Enter quantities or select all remaining items. The return restores those quantities and reduces outstanding debt before calculating a refund. The discount is allocated by the original pre-discount line values. For QR or bank payments, confirm the exact refund with the provider before recording it. Changing quantities clears the confirmation. The API checks that the confirmed amount matches the calculated refund. This remains a manual provider check.
- Profit reports use Bangkok dates and group currencies separately. Record expenses with unique references. Sales count on the checkout date and returns count on the return date. Overview shows net sales and counts sales that have items remaining. New sales save each item's weighted average cost at checkout. Customer returns reverse the saved item costs, including rounding on partial returns. Older receipts keep their original costs. Where only a receipt total exists, returns use proportional allocation by original pre-discount value. Missing costs leave the affected profit estimate unavailable. Setting a cost later does not reprice an earlier sale.
- **Product margins** and **Payment methods** cover sales made during the selected dates after all returns recorded against them to date. These totals can differ from the summary when a return falls outside the sale period. Use **Download Excel** for three numeric worksheets covering the summary, product margins and payment methods, or **Print / Save PDF** for the browser print layout.

## Local account provisioning

Use the local migrator from a terminal. It prompts for a new password and refuses duplicate email addresses. Set the employee role to cashier, manager or warehouse. Replace the example email, name and branch code before running.

```sh
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate php artisan pos:provision ace-market warehouse employee@example.test "Warehouse staff" --branch=MAIN
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate php artisan pos:provision second-store owner second@example.test "Second owner" --new-shop="Second Store"
```

## Database archives

On the first invocation of scripts/start-local.sh each day a custom PostgreSQL archive is created in ~/Library/Application Support/Ace POS/Backups. No background job runs while the app is idle. To create another snapshot run `sh infra/scripts/backup-local.sh --snapshot`. The archives are private local files containing application records and password hashes. Keep them outside Git. They require the login roles and matching service secrets for a full deployment restore. Review disk usage regularly. No automatic deletion is enabled.

## Drafts

When asked about unsaved changes, cancel to continue editing or confirm to leave. This applies to day closing, data entry forms, branch switches and sign-out. The open cart stays available when switching between Register and My sales. Browser close warnings depend on the browser and do not save drafts.

## Local verification

```sh
docker compose -f infra/compose.yaml ps
sh infra/scripts/check-boundaries.sh
pnpm --filter @pos/pos --filter @pos/console typecheck
pnpm --filter @pos/pos --filter @pos/console lint
pnpm --filter @pos/money test
node scripts/validate-contracts.mjs
```

With a current POS build, Playwright available to Node and Chromium available to Playwright, run `node scripts/test-stability.cjs`. It starts its own temporary frontend on port 3417, intercepts API requests with synthetic data and closes the browser and server afterwards. Set `CHROMIUM_PATH` for an existing Chromium executable if needed. The suite covers offline recovery, drafts, history and returns, category browsing, cash shortcuts, held sales, mobile checkout, owner charts, stock valuation, transfers, supplier returns, shift reconciliation, the profit workbook, keyboard scanner input and thermal receipt layouts in all three languages.

The identity suite **replaces test fixtures in pos_test**. Run it only with explicit approval on a verified disposable stack with its own database, Redis, credentials and network. A database name alone does not establish isolation. The suite includes ConcurrentCheckoutTest, which starts two PHP workers through Symfony Process and checks that only one sale is committed for the last unit or a simultaneous retry.

```sh
docker compose -f infra/compose.yaml --profile test build api test
sh infra/scripts/test-identity.sh
```

## Applying later changes

Phase 3 adds two forward-only migrations, `2026_12_20_010000_branch_operations.php` and `2026_12_20_020000_moving_average.php`. Before rollout, confirm target and migration approval, verify a recoverable backup, finish offline sync and pause checkouts. After deployment, set opening costs for existing stock in each branch before resuming trade. No historical sales are recalculated.

The Docker runtime contains a copy of the API code. For reviewed backend changes, build the runtime, apply pending migrations and restart the API services.

```sh
docker compose -f infra/compose.yaml build api
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate
docker compose -f infra/compose.yaml up -d --no-build --wait api login platform
```

Stop the frontend servers before rebuilding them. Run the following commands after updating the frontend code or its public API URLs.

```sh
pnpm install --frozen-lockfile --filter @pos/access --filter @pos/money --filter @pos/console --filter @pos/pos
pnpm --filter @pos/pos --filter @pos/console build
sh scripts/start-local.sh
```

## Local operating notes

- The two demo roles use separate accounts. The migrator-only command `pos:demo` initializes only an empty local `pos` database. It reads two different passwords from standard input and refuses to overwrite populated tables.
- Both apps share a five-attempt login allowance per normalized email per minute. Repeated requests can temporarily delay a legitimate user. Keep that tradeoff in mind before deploying.
- The migration for tenant write policies and append-only audit permissions is forward-only. Rolling back code preserves the restrictions. Global permission updates are reserved for the migrator.
- Login uses an online session. Keep an authenticated register open to record offline cash sales. Keep local credentials and environment files private.
- The existing storage volumes hold database and Redis data. A source archive excludes both data and secrets.
