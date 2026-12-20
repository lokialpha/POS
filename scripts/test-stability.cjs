// Run against an already built POS using Playwright. No live API or user profile.
const assert = require("node:assert/strict");
const { spawn } = require("node:child_process");
const { once } = require("node:events");
const path = require("node:path");
const { chromium } = require("playwright");

const app = "http://127.0.0.1:3417";
const branch = "main";
const product = (id) => ({ id, name: "Tea " + id, stock: 1, price: 10000, barcode: id, category: "Drinks" });
const tea = { ...product("tea"), barcode: "0007123", name: "Milk Tea · Jasmine & Brown Sugar", price: 1800, stock: 2 };
const sale = {
  id: "receipt-ABCD1234", lines: JSON.stringify([{ ...product("A"), qty: 2 }]),
  created_at: "2026-06-01T00:00:00Z", currency: "THB", total: 20000, cash: 0,
  payment_method: "qr", payment_ref: "QR-01", transferred: 20000, discount: 0,
  returned_gross: 0, refunded: null, profile: { name: "Old shop" },
};
const button = (page, name) => page.getByRole("button", { name, exact: true });
const menu = (page, name) => button(page.locator("nav"), name);
const failures = [];

async function setup(browser, role, mode) {
  const context = await browser.newContext({ serviceWorkers: "block" });
  context.setDefaultTimeout(5000);
  await context.addCookies([{ url: app, name: "XSRF-TOKEN", value: "fixture" }]);
  const state = { stock: 1, writes: 0, searches: [], refunds: [], days: [], currency: mode === "mmk" ? "MMK" : mode === "usd" ? "USD" : "THB" };
  state.operations = [];
  state.shifts = [];
  if (mode === "operations") state.stock = 12;
  context.on("page", (page) => page.on("pageerror", (e) => failures.push(e.message)));
  await context.route("**/*", async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const headers = {
      "access-control-allow-origin": app,
      "access-control-allow-credentials": "true",
      "access-control-allow-methods": "GET, POST, OPTIONS",
      "access-control-allow-headers": "content-type,x-xsrf-token",
    };
    if (req.method() === "OPTIONS") return route.fulfill({ status: 204, headers });
    const respond = (json, status = 200) => route.fulfill({ json, status, headers });
    const endpoint = url.pathname.replace(/^\/api\/v1/, "");
    if (endpoint === "/sanctum/csrf-cookie") return respond({});
    if (endpoint === "/me") return respond({
      user: { id: "test", name: "Test" }, role, tenant_name: "Test shop", memberships: [],
    });
    if (endpoint === "/branches") return respond({
      branches: [branch, "second"].map((id) => ({ id, status: "active", name: id })),
    });
    if (endpoint === "/report") {
      if (!["owner", "manager"].includes(role)) failures.push("Unprivileged report request");
      const { day, period, branch: requested } = Object.fromEntries(url.searchParams);
      if (requested !== branch || period !== "day") failures.push("Unexpected report scope");
      state.days.push(day);
      if (mode === "report-failure") return respond({}, 503);
      if (mode === "operations" && url.searchParams.get("details") === "1") {
        return respond({
          rows: [{ currency: "THB", net: 20000, returned: 10000, profit: 13000, cost: 6000, expenses: 1000, missing: 0 }],
          items: [{ product_id: "A", currency: "THB", name: "Tea A", units: 2, net: 20000, cost: 6000 }],
          methods: [{ currency: "THB", payment_method: "cash", orders: 2, sold: 30000, returned: 10000, net: 20000 }],
        });
      }
      if (mode !== "charts") return respond({ rows: [] });
      return respond({ rows: [
        { currency: "THB", net: 20000, profit: new Date(day).getUTCDay() === 0 ? -100 : 1000 },
        { currency: "USD", net: 500, profit: null },
      ] });
    }
    if (mode === "operations" && ["/purchase-returns", "/opening-costs", "/transfers", "/shifts"].includes(endpoint)) {
      const payload = req.postDataJSON();
      state.operations.push(payload);
      if (endpoint === "/shifts") {
        if (payload.shift_id) {
          Object.assign(state.shifts[0], payload, { closed_at: sale.created_at, expected: 18000 });
        } else {
          state.shifts = [{ ...payload, id: "shift", actor: "Test", cash: 8000, orders: 2, digital: 2500, created_at: sale.created_at }];
        }
      }
      if (endpoint === "/opening-costs") state.cost = payload.unit_cost;
      if (endpoint === "/transfers" || endpoint === "/purchase-returns") state.stock -= payload.qty;
      return respond({ id: "saved" });
    }
    if (endpoint === "/register") {
      if (mode === "refresh" && state.writes === 2) return respond({}, 503);
      return respond({
        products: mode === "printer" ? [tea] : mode === "catalog"
          ? Array.from({ length: 125 }, (_, i) => ({
              ...product(String(i)), category: "Shelf " + Math.floor(i / 5), stock: i === 124 ? state.stock : 1,
            }))
          : [{ ...product("A"), revision: 1, stock: state.stock }, product("B")],
        events: [],
        sales: mode === "charts" ? [
          { ...sale, returned_gross: 10000, returned_qty: '{"A":1}' },
          { ...sale, id: "old-refund", returned_gross: sale.total },
        ] : [],
        staff: [], profile: { currency: state.currency }, profiles: {}, today: { orders: 0, totals: [] },
        customers: mode === "promotion" ? [{ id: "member", name: "Sample buyer", phone: "1234", active: true }] : [],
        promotions: mode === "promotion" ? [{ id: "discount", code: "Member", percent: state.percent ?? 10, active: true }] : [],
        suppliers: [], collection: [], payment: [], entries: [], shifts: state.shifts,
        ...(role === "owner" && mode === "operations" ? {
          values: state.cost ? { A: state.cost * state.stock } : {}, transfers: [], supplier_returns: [],
          purchases: [{ id: "inv", currency: "THB", supplier_name: "Supplier", invoice: "INV-42", total: 36000,
            unpaid: 5000, actor: "Test", created_at: sale.created_at,
            lines: JSON.stringify([{ ...product("A"), qty: 12, cost: 3000 }]) }],
          payment: [{ id: "inv", due: 5000 }],
        } : {}),
      });
    }
    if (endpoint === "/sales/lookup") {
      if (mode === "printer" && state.payload?.request_id === url.searchParams.get("request_id")) {
        return respond({ sale: {
          ...sale, id: "receipt-00002468", currency: "MMK", profile: { name: "Ace Market", footer: "Demo" },
          lines: JSON.stringify([{ ...tea, qty: 2 }]), total: 3600, cash: state.payload.cash,
          payment_method: "cash", payment_ref: null, transferred: 0,
        } });
      }
      if (mode === "catalog" && state.payload && state.payload.request_id === url.searchParams.get("request_id")) {
        return respond({ sale: {
          ...sale, lines: JSON.stringify([{ ...product("124"), qty: 1 }]),
          cash: state.payload.cash, total: 10000, payment_method: "cash", payment_ref: null, transferred: 0,
        } });
      }
      return respond({ sale: null });
    }
    if (endpoint === "/sales" && req.method() === "POST") {
      state.payload = req.postDataJSON();
      if (++state.writes === 1) state.stock = 0;
      if (state.writes === 2 && mode === "conflict") return respond({}, 409);
      if (state.writes === 2 && mode === "network") return route.abort();
      return respond({ id: "sold" });
    }
    if (endpoint === "/sales") {
      state.searches.push(Object.fromEntries(url.searchParams));
      const older = url.searchParams.has("before");
      return respond({ sales: [older ? sale : { ...sale, id: "receipt-00000001" }], next: older ? null : "cursor" });
    }
    if (endpoint === "/closing") return respond({ totals: { cash: 0, refund_cash: 0, qr: 0, bank: 0,
      refund_qr: 0, refund_bank: 0, collection: 0, payment: 0, purchases: 0, expense: 0 }, token: "snapshot", history: [] });
    if (endpoint === "/accounts") {
      state.refunds.push(req.postDataJSON());
      return respond({ id: "saved" });
    }
    if (url.origin === app && req.method() === "GET" && !url.pathname.startsWith("/api/")) return route.continue();
    failures.push("Unexpected request: " + url.pathname);
    return route.abort();
  });
  const page = await context.newPage();
  await page.goto(app);
  return { context, page, state };
}

async function checkSync(browser, mode) {
  const { context, page, state } = await setup(browser, "cashier", mode);
  await button(page, "Work offline").click();
  await page.locator(".product-folder").filter({ hasText: "Drinks" }).click();
  for (const id of ["A", "B"]) {
    await page.locator(".product-pick").filter({ hasText: "Tea " + id }).click();
    await button(page, "Exact cash").click();
    await button(page, "Save cash sale locally").click();
    await button(page, "Exact cash").waitFor({ state: "hidden" });
  }
  const sibling = await context.newPage();
  await sibling.goto(app);
  await button(sibling, "Work offline").click();
  await button(page, "Sync sales").click();
  const first = page.locator(".product-pick").filter({ hasText: "Tea A" });
  await sibling.getByText(/Stock changed\. Refresh/).waitFor();
  if (mode !== "success") {
    await page.getByText(/Stock changed\. Refresh/).waitFor();
    await page.locator("fieldset:not([disabled])").first().waitFor();
    assert.equal(await first.isDisabled(), true);
    assert.doesNotMatch(await first.innerText(), /1 available/);
    if (mode !== "refresh") {
      await page.locator("nav .refresh").click();
      await page.getByText(/Stock changed\. Refresh/).waitFor({ state: "hidden" });
    }
  } else {
    await page.getByText("Offline sales synced.").waitFor();
  }
  if (mode !== "refresh") {
    assert.equal(await first.isDisabled(), true);
    assert.match(await first.innerText(), /0 available/);
  }
  assert.equal(state.writes, 2);
  const queued = await page.evaluate(() => JSON.parse(localStorage.getItem("ace.checkout.v1:test:main:offline") || "[]"));
  assert.equal(queued.length, ["network", "conflict"].includes(mode) ? 1 : 0);
  await context.close();
  console.log("PASS offline stock, queue and second tab", mode);
}

async function checkDrafts(browser) {
  const { context, page } = await setup(browser, "owner");
  await menu(page, "Customers").click();
  const name = page.getByLabel("Customer name");
  await name.fill("New customer");
  page.once("dialog", (dialog) => dialog.dismiss());
  await menu(page, "Suppliers").click();
  assert.equal(await name.inputValue(), "New customer");
  page.once("dialog", (dialog) => dialog.accept());
  await menu(page, "Suppliers").click();
  await page.getByLabel("Supplier name").waitFor();
  await context.close();

  const cashier = await setup(browser, "cashier");
  await cashier.page.locator(".product-folder").filter({ hasText: "Drinks" }).click();
  await cashier.page.locator(".product-pick").first().click();
  cashier.page.once("dialog", (dialog) => dialog.dismiss());
  await button(cashier.page, "Sign out").click();
  await button(cashier.page, "Exact cash").waitFor();
  await cashier.context.close();
  console.log("PASS guard for customer drafts and sign-out with an open cart");
}

async function checkOwner(browser) {
  const { context, page, state } = await setup(browser, "owner");
  await menu(page, "Day closing").click();
  await button(page, "Load closing totals").click();
  const count = page.getByLabel("Counted cash");
  await count.fill("150");
  page.once("dialog", (dialog) => dialog.dismiss());
  await menu(page, "Sales").click();
  assert.equal(await count.inputValue(), "150");
  page.once("dialog", (dialog) => dialog.dismiss());
  await page.getByLabel("Store and branch").selectOption("second");
  assert.equal(await page.getByLabel("Store and branch").inputValue(), branch);
  page.once("dialog", (dialog) => dialog.accept());
  await menu(page, "Sales").click();
  await page.getByLabel("Find a receipt").fill("QR-01");
  await page.getByLabel("From (Bangkok)").fill("2026-06-01");
  await page.getByLabel("Through (Bangkok)").fill("2026-06-02");
  await button(page, "Search").click();
  await button(page, "Next").click();
  await page.getByText("Page 2").waitFor();
  assert.deepEqual(state.searches.at(-1), { branch, q: "QR-01", from: "2026-06-01", to: "2026-06-02", before: "cursor" });
  await page.setViewportSize({ width: 360, height: 780 });
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await page.getByRole("button", { name: /ABCD1234/ }).click();
  await page.getByText("Old shop", { exact: true }).waitFor();
  await button(page, "Return items").click();
  const quantity = page.locator(".return-form input[type=number]");
  const confirmed = page.locator(".return-form input[type=checkbox]");
  const submit = button(page, "Record return");
  await quantity.fill("1");
  await confirmed.check();
  await quantity.fill("2");
  assert.equal(await confirmed.isChecked(), false);
  assert.equal(await submit.isDisabled(), true);
  await confirmed.check();
  await button(page, "Select all remaining").click();
  assert.equal(await confirmed.isChecked(), false);
  await page.getByLabel("Reason").fill("Fixture return");
  await confirmed.check();
  await submit.click();
  await submit.waitFor({ state: "hidden" });
  assert.equal(state.refunds.length, 1);
  assert.equal(state.refunds[0].amount, 20000);
  assert.equal(state.refunds[0].confirmed_refund, 20000);
  await button(page, "Previous").click();
  await page.getByText("Page 1").waitFor();
  await Promise.all([
    page.waitForResponse((r) => r.url().endsWith("/sales?branch=main")),
    button(page, "Reset").click(),
  ]);
  assert.deepEqual(state.searches.at(-1), { branch });
  await context.close();
  console.log("PASS unsaved closing, receipt history, mobile width and refund confirmation");
}

async function checkRegister(browser) {
  const { context, page, state } = await setup(browser, "cashier");
  const input = page.locator(".cash-entry input");
  const pick = page.locator(".product-pick").first();
  await page.locator(".favorite-toggle").first().click();
  await page.locator(".pinned").click();
  assert.equal(await page.locator(".product-pick").count(), 1);
  await pick.click();
  await page.locator(".note-keys button").filter({ hasText: /^\+100$/ }).click();
  await page.locator(".note-keys button").filter({ hasText: /^\+50$/ }).click();
  assert.equal(await input.inputValue(), "150.00");
  assert.match(await page.locator(".cash-summary").innerText(), /Change[\s\S]*50\.00/);
  await button(page, "Reset").click();
  assert.equal(await input.inputValue(), "");
  assert.ok(await button(page, "Complete sale").isDisabled());
  await button(page, "Exact cash").click();
  page.once("dialog", (dialog) => dialog.accept());
  await button(page, "Hold sale").click();
  await page.getByText("Sale held.", { exact: true }).waitFor();
  await page.reload();
  await page.locator(".held-open").click();
  assert.match(await page.locator(".held-dialog").innerText(), /Tea A × 1/);
  state.stock = 0;
  await button(page, "Resume sale").click();
  await page.locator(".held-dialog").getByText(/Stock or prices changed/).waitFor();
  assert.equal(await page.locator(".held-dialog article").count(), 1);
  state.stock = 1;
  const sibling = await context.newPage();
  await sibling.goto(app);
  await sibling.locator(".held-open").click();
  await button(page, "Resume sale").click();
  await input.waitFor();
  assert.equal(await input.inputValue(), "");
  await sibling.locator(".held-dialog article").waitFor({ state: "hidden" });
  assert.equal(await sibling.locator(".basket-lines .row").count(), 0);
  await button(page, "Hold sale").click();
  await page.locator(".held-open").click();
  page.once("dialog", (dialog) => dialog.accept());
  await button(page, "Discard").click();
  await page.locator(".held-dialog").waitFor({ state: "hidden" });
  assert.ok(await page.locator(".held-open").isDisabled());
  assert.equal(state.writes, 0);
  assert.deepEqual(state.days, []);
  await context.close();
  console.log("PASS favorites, additive cash, held sale reload, stock mismatch, resume, tab sync and discard");
}

async function checkScreens(browser, mode) {
  const { context, page } = await setup(browser, "cashier", mode);
  await page.locator(".product-pick").first().click();
  for (const width of [820, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 800 });
    for (const language of ["en", "my", "th"]) {
      await page.locator(".ace-language").selectOption(language);
      await page.locator("html[lang=" + language + "]").waitFor({ state: "attached" });
      const mobile = width < 760;
      if (mobile) await page.locator(".mobile-cart").click();
      const input = page.locator(".cash-entry input");
      await input.waitFor();
      await input.fill("");
      await page.locator(".note-keys button").first().click();
      assert.equal(await input.inputValue(), mode === "mmk" ? "500" : "1.00");
      assert.deepEqual(await page.evaluate(() =>
        [document.documentElement, ...document.querySelectorAll(".workspace-groups,.checkout,.checkout-dialog,.mast")]
          .filter((node) => node.scrollWidth > node.clientWidth + 1)
          .map((node) => node.className || "document")), [], language + " at " + width);
      if (mobile) await page.locator(".cart-back").click();
    }
  }
  await context.close();
  console.log("PASS tablet and phone cart, three languages and denominations", mode);
}

async function checkHeldScope(browser) {
  const { context, page, state } = await setup(browser, "cashier", "promotion");
  await page.locator(".product-pick").first().click();
  const customer = page.locator(".order-options select").first();
  const promo = page.locator(".order-options select").last();
  await customer.selectOption("member");
  await promo.selectOption("discount");
  await page.locator(".order-options input[type=checkbox]").check();
  await button(page, "Hold sale").click();
  await page.getByText("Sale held.").waitFor();
  const storage = await page.evaluate(() => localStorage.getItem("ace.held.v1:test:main"));
  assert.doesNotMatch(storage, /Sample buyer|"phone"|cash|payment_ref|verified|credit/);
  const branchSelect = page.getByLabel("Store and branch");
  await branchSelect.selectOption("second");
  await page.locator(".held-open:disabled").waitFor();
  assert.equal(await page.locator(".held-open b").innerText(), "0");
  await branchSelect.selectOption("main");
  await page.locator(".held-open").click();
  state.percent = 15;
  await button(page, "Resume sale").click();
  await page.locator(".held-dialog").getByText(/promotion changed/).waitFor();
  state.percent = 10;
  await button(page, "Resume sale").click();
  await customer.waitFor();
  assert.equal(await customer.inputValue(), "member");
  assert.equal(await promo.inputValue(), "discount");
  assert.equal(await page.locator(".order-options input[type=checkbox]").isChecked(), false);
  assert.match(await page.locator(".checkout-total").innerText(), /90\.00/);
  assert.equal(state.writes, 0);
  await context.close();
  console.log("PASS held sale branch isolation, promotion recheck, customer and credit reset");
}

async function checkCatalog(browser) {
  const { context, page, state } = await setup(browser, "cashier", "catalog");
  await page.setViewportSize({ width: 390, height: 844 });
  const cards = page.locator(".product-pick");
  await cards.first().waitFor();
  assert.equal(await cards.count(), 48);
  await button(page, "Show more products").click();
  assert.equal(await cards.count(), 96);
  await button(page, "Categories").click();
  const picker = page.locator(".folder-dialog");
  assert.equal(await picker.locator(".product-folder").count(), 26);
  await picker.locator(".product-folder").filter({ hasText: "Shelf 24" }).click();
  await picker.waitFor({ state: "hidden" });
  assert.equal(await cards.count(), 5);
  const search = page.getByRole("searchbox");
  await search.fill("Tea 99");
  assert.equal(await cards.count(), 1);
  await search.fill("124");
  await search.press("Enter");
  await page.locator(".mobile-cart").click();
  await button(page, "QR").click();
  await page.getByLabel("Transaction reference").fill("TEST-01");
  await button(page, "Hold sale").click();
  await page.locator(".checkout-dialog").getByText(/Clear the payment reference/).waitFor();
  assert.equal(state.writes, 0);
  await button(page, "Cash").click();
  await page.getByText(/Clear the payment reference/).first().waitFor({ state: "hidden" });
  await page.locator(".note-keys button").filter({ hasText: /^\+100$/ }).click();
  await page.locator(".note-keys button").filter({ hasText: /^\+20$/ }).click();
  await button(page, "Complete sale").click();
  const receipt = page.getByRole("dialog", { name: "Receipt" });
  await receipt.waitFor();
  assert.match(await receipt.innerText(), /Change\s+THB\s*20\.00/);
  assert.equal(state.writes, 1);
  assert.equal(state.payload.cash, 12000);
  assert.equal(state.payload.payment_ref, undefined);
  assert.deepEqual(state.payload.items, [{ id: "124", qty: 1, price: 10000 }]);
  await button(receipt, "Close").click();
  assert.equal(await page.locator(".mobile-cart").count(), 0);
  await context.close();
  console.log("PASS 125 products, 25 category folders, barcode, payment reference protection and mobile cash receipt");
}

async function checkInsights(browser) {
  const { context, page, state } = await setup(browser, "owner", "charts");
  await page.locator(".week-chart").waitFor();
  assert.equal(new Set(state.days).size, 7);
  assert.equal(state.days.length, 7);
  assert.equal(await page.locator(".week-chart button").count(), 7);
  assert.match(await page.locator(".trend-summary strong").innerText(), /1,400\.00/);
  assert.equal(await page.locator(".ranked b").innerText(), "1");
  await button(page, "Estimated profit").click();
  assert.equal(await page.locator(".week-chart [data-loss=true]").count(), 1);
  assert.match(await page.locator(".trend-summary strong").innerText(), /59\.00/);
  await page.locator(".week-chart button").first().click();
  assert.equal(await page.locator(".week-chart button").first().getAttribute("aria-pressed"), "true");
  await page.locator(".trend select").selectOption("USD");
  assert.equal(await page.locator(".trend-summary strong").innerText(), "—");
  await button(page, "Net sales").click();
  assert.equal(await page.locator(".trend-summary strong").innerText(), "$35.00");
  await context.close();
  const failed = await setup(browser, "manager", "report-failure");
  await failed.page.locator(".trend [role=alert]").waitFor();
  assert.equal(await failed.page.locator(".week-chart").count(), 0);
  await failed.context.close();
  console.log("PASS owner chart, currency separation, missing costs, net product quantities and failed report");
}

async function checkOperations(browser) {
  const { context, page, state } = await setup(browser, "owner", "operations");
  const approve = async (scope, action) => {
    page.once("dialog", (dialog) => dialog.accept());
    await Promise.all([
      page.waitForResponse((r) => r.url().includes("/register?branch=")),
      button(scope, action).click(),
    ]);
  };
  await menu(page, "Stock value").click();
  const first = page.locator(".value-list button").first();
  await first.click();
  await page.locator("input[name=unit_cost]").fill("30.00");
  await approve(page, "Set cost");
  assert.equal(state.operations[0].unit_cost, 3000);
  await first.click();
  await page.getByLabel("Destination branch").selectOption("second");
  await page.locator("input[name=qty]").fill("2");
  await page.locator(".stock-action input[name=note]").fill("Move to kiosk");
  await approve(page, "Transfer stock");
  assert.equal(state.operations[1].destination, "second");
  assert.equal(state.operations[1].qty, 2);
  assert.equal(state.operations[1].revision, 1);
  await menu(page, "Purchases").click();
  await page.getByText(/Supplier · INV-42/).click();
  const ret = page.locator(".return-purchase");
  await ret.locator("select").selectOption("A");
  await ret.locator("input[type=number]").fill("3");
  await ret.locator("input[name=note]").fill("Wrong item");
  assert.match(await ret.innerText(), /40\.00/);
  await approve(ret, "Record supplier return");
  assert.equal(state.operations[2].refund, 4000);
  assert.equal(state.operations[2].due, 5000);
  assert.equal(new Set(state.operations.map((p) => p.request_id)).size, 3);
  await menu(page, "Profit").click();
  await button(page, "Run report").click();
  await page.locator(".report-detail").waitFor();
  assert.match(await page.locator(".report-detail").innerText(), /140\.00/);
  const [download] = await Promise.all([page.waitForEvent("download"), button(page, "Download Excel").click()]);
  const Excel = require("../packages/access/node_modules/exceljs");
  const book = new Excel.Workbook();
  await book.xlsx.readFile(await download.path());
  assert.equal(book.worksheets.length, 3);
  assert.equal(book.worksheets[0].getCell("F4").value, 130);
  assert.equal(book.worksheets[1].getCell("F4").value, 140);
  assert.equal(book.worksheets[2].getCell("F4").value, 200);
  await context.close();
  console.log("PASS opening valuation, transfer, supplier return, report margins and numeric workbook");
}

async function checkShift(browser) {
  const { context, page, state } = await setup(browser, "cashier", "operations");
  await page.setViewportSize({ width: 390, height: 844 });
  await menu(page, "Shifts").click();
  await page.getByLabel(/Opening cash/).fill("100");
  page.once("dialog", (dialog) => dialog.accept());
  await button(page, "Open shift").click();
  await page.getByLabel(/Counted cash/).fill("179");
  assert.ok(await page.getByLabel("Reason").evaluate((field) => field.required));
  await page.getByLabel(/Counted cash/).fill("180");
  page.once("dialog", (dialog) => dialog.accept());
  await button(page, "Close shift").click();
  await button(page, "Open shift").waitFor();
  assert.equal(state.operations[0].opening, 10000);
  assert.equal(state.operations[1].orders, 2);
  assert.equal(state.operations[1].counted, 18000);
  assert.equal(state.operations[1].shift_id, "shift");
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await context.close();
  console.log("PASS mobile optional shift, opening float, counted cash and discrepancy guard");
}

async function checkScannerAndPrint(browser) {
  const { context, page, state } = await setup(browser, "cashier", "printer");
  const input = page.getByRole("searchbox");
  await input.click();
  const scan = async (barcode) => {
    await page.keyboard.type(barcode);
    await page.keyboard.press("Enter");
  };
  await scan("007123");
  await page.getByText("No matching barcode.", { exact: true }).waitFor();
  await input.fill("");
  await scan("0007123");
  await scan("0007123");
  await scan("0007123");
  await page.getByRole("alert").filter({ hasText: "Quantity exceeds availability or register limit." }).waitFor();
  assert.equal(await input.inputValue(), "");
  assert.equal(state.writes, 0);
  await button(page, "Exact cash").click();
  await button(page, "Complete sale").click();
  const receipt = page.getByRole("dialog", { name: "Receipt" });
  await receipt.waitFor();
  assert.deepEqual(state.payload.items, [{ id: "tea", qty: 2, price: 1800 }]);
  assert.equal(state.payload.cash, 3600);
  assert.equal(state.writes, 1);
  const paper = page.locator(".slip .receipt-actions select");
  assert.equal(await paper.inputValue(), "auto");
  await page.evaluate(() => { window.print = () => { document.body.dataset.printed = "yes"; }; });
  await button(receipt, "Print receipt").click();
  assert.equal(await page.locator("body").getAttribute("data-printed"), "yes");
  for (const [width, printable] of [[58, 48], [80, 72]]) {
    await paper.selectOption(String(width));
    for (const lang of ["en", "my", "th"]) {
      await page.locator("select.ace-language").selectOption(lang, { force: true });
      await page.emulateMedia({ media: "print" });
      await page.setViewportSize({ width: Math.round(width * 96 / 25.4), height: 880 });
      const slip = page.locator(".slip");
      const layout = await slip.evaluate(async (el) => {
        await document.fonts.ready;
        return {
          mm: el.getBoundingClientRect().width * 25.4 / 96,
          clipped: [el, ...el.querySelectorAll(".row, .row span, p")].some((row) => row.scrollWidth > row.clientWidth + 1),
        };
      });
      assert.ok(Math.abs(layout.mm - printable) < 0.3, JSON.stringify(layout));
      assert.equal(layout.clipped, false);
      assert.equal(await paper.isVisible(), false);
      assert.equal(await page.locator(".mast").isVisible(), false);
      assert.match(await slip.innerText(), /3,600/);
      const pdf = await page.pdf({ width: width + "mm", height: Math.ceil((await slip.boundingBox()).height * 25.4 / 96 + 5) + "mm", displayHeaderFooter: false });
      assert.ok(pdf.length > 2000);
      await page.emulateMedia({ media: "screen" });
      await page.setViewportSize({ width: 1280, height: 900 });
    }
  }
  await page.locator("select.ace-language").selectOption("en", { force: true });
  await button(receipt, "Close").click();
  assert.ok(await input.evaluate((el) => document.activeElement === el));
  assert.equal(await page.evaluate(() => localStorage.getItem("ace.receipt.paper.v1")), "80");
  assert.equal(state.writes, 1);
  await context.close();
  console.log("PASS keyboard scans, leading zeros, overstock, focus, single checkout, 58/80 mm receipts in three languages");
}

async function main() {
  const cwd = path.resolve(__dirname, "../frontend/pos");
  const server = spawn(process.execPath, ["node_modules/next/dist/bin/next", "start", "--hostname", "127.0.0.1", "--port", "3417"], {
    cwd, env: { ...process.env, NEXT_TELEMETRY_DISABLED: "1" }, stdio: ["ignore", "pipe", "inherit"],
  });
  let browser;
  try {
    await new Promise((resolve, reject) => {
      server.on("exit", () => reject(new Error("Test server exited before startup")));
      server.stdout.on("data", (chunk) => { if (/Ready|ready in/i.test(String(chunk))) resolve(); });
      const timer = setTimeout(() => reject(new Error("Server startup timeout")), 15000);
      timer.unref();
    });
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
    for (const mode of ["conflict", "network", "refresh", "success"]) await checkSync(browser, mode);
    await checkOwner(browser);
    await checkDrafts(browser);
    await checkRegister(browser);
    await checkScreens(browser, "mmk");
    await checkScreens(browser, "usd");
    await checkInsights(browser);
    await checkHeldScope(browser);
    await checkCatalog(browser);
    await checkOperations(browser);
    await checkShift(browser);
    await checkScannerAndPrint(browser);
    assert.deepEqual(failures, []);
  } finally {
    if (browser) await browser.close();
    if (server.exitCode === null && server.kill()) await once(server, "exit");
  }
}
main().catch((error) => { console.error(error); process.exitCode = 1; });
