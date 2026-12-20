import { trackDraft } from "./drafts";
import { useLanguage } from "./language";
import { useState, type FormEvent } from "react";
import { amount, decimal, formatMoney as money } from "./business";
import { type session } from "./session";

type Customer = { id: string; name: string; phone: string; active: boolean; revision: number };
type Due = {
  id: string;
  currency: string;
  party: string;
  invoice?: string;
  due: number;
  created_at: string;
  customer_id?: string;
};
type Details = {
  items?: { product_id: string; currency: string; name: string; units: number; net: number; cost: number | null }[];
  methods?: { currency: string; payment_method: "qr" | "bank" | "cash"; orders: number; sold: number; returned: number; net: number }[];
};
const tender = { qr: "QR", bank: "Bank transfer", cash: "Cash" };
export type Report = {
  currency: string;
  net: number;
  returned: number;
  expenses: number;
  missing: number;
  cost: number | null;
  profit: number | null;
  variance?: number | null;
};
export type AccountsData = {
  customers?: Customer[];
  promotions?: { id: string; code: string; percent: number; active: boolean }[];
  payment?: Due[];
  collection?: Due[];
  entries?: {
    id: string;
    kind: string;
    actor: string;
    created_at: string;
    currency: string;
    amount: number;
    note: string;
    sale_id?: string;
    purchase_id?: string;
  }[];
};
type Props = {
  store: string;
  tab: string;
  canLeave: () => boolean;
  data: AccountsData;
  currency: string;
  client: ReturnType<typeof session>;
  branch: string;
  save: (fields: Record<string, unknown>, done: () => void) => void;
};
const date = (s: string) => new Date(s).toLocaleDateString("en-GB", { timeZone: "Asia/Bangkok" });
const step = (c: string) => (c === "MMK" ? 1 : 0.01);
export function Accounts({ data, tab, currency, save, client, branch, store, canLeave }: Props) {
  const { t } = useLanguage();
  const [edit, select] = useState<Customer>();
  const [status, message] = useState("");
  const [query, filter] = useState("");
  const [summary, show] = useState<Report[]>();
  const [details, setDetails] = useState<Details>({});
  const [reportTitle, setReportTitle] = useState("");
  const [exporting, setExporting] = useState(false);
  const [loading, wait] = useState(false);
  const [side, switchSide] = useState<"collection" | "payment">("collection");
  const matches = (text: string) => text.toLowerCase().includes(query.trim().toLowerCase());
  const search = (
    <input
      aria-label={t("Search accounts")}
      type="search"
      placeholder={t("Search name or reference")}
      value={query}
      onChange={(e) => filter(e.target.value)}
    />
  );
  function submit(e: FormEvent<HTMLFormElement>, kind: string, row?: Due) {
    e.preventDefault();
    const form = e.currentTarget;
    const values = new FormData(form);
    const fields: Record<string, unknown> = { kind, ...Object.fromEntries(values) };
    if (kind === "customer")
      Object.assign(fields, { id: edit?.id, revision: edit?.revision, active: values.has("active") });
    if (values.has("amount")) {
      const unit = row?.currency || currency;
      const n = amount(String(values.get("amount")), unit);
      if (!Number.isSafeInteger(n) || n <= 0) return message(t("Check the amount."));
      if (
        !confirm(
          t(
            kind === "collection"
              ? "Collect {amount} · {party}?"
              : kind === "payment"
                ? "Pay {amount} · {party}?"
                : "Record expense {amount} · {party}?",
            { amount: money(n, unit), party: row?.party || String(fields.note) },
          ),
        )
      )
        return;
      Object.assign(fields, { currency: unit, amount: n, id: row?.id, expected: row?.due });
    }
    message("");
    save(fields, () => {
      form.reset();
      select(undefined);
      show(undefined);
      message(t("Saved successfully."));
    });
  }
  async function report(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const data = new FormData(e.currentTarget);
    wait(true);
    message("");
    show(undefined);
    try {
      const result = await client.request<Details & { rows: Report[] }>(
        "/report?details=1&branch=" + branch + "&day=" + data.get("day") + "&period=" + data.get("period"),
      );
      setReportTitle(String(data.get("day")).slice(0, data.get("period") === "month" ? 7 : 10));
      setDetails(result);
      show(result.rows);
    } catch {
      message("Unable to load this report. Refresh and try again.");
    } finally {
      wait(false);
    }
  }
  async function downloadReport() {
    if (!summary || exporting) return;
    setExporting(true);
    message("");
    try {
      const { default: ExcelJS } = await import("exceljs");
      const book = new ExcelJS.Workbook();
      const sheet = book.addWorksheet(t("Profit and loss"));
      sheet.addRow([store, reportTitle, "Asia/Bangkok"]);
      sheet.addRow([t("Estimated profit and loss")]);
      sheet.addRow(
        [
          "Currency",
          "Net sales",
          "Returns",
          "Estimated cost",
          "Expenses",
          "Estimated profit",
          "Entries missing costs",
          "Supplier return variance",
        ].map((label) => t(label)),
      );
      for (const row of summary) {
        const scale = row.currency === "MMK" ? 1 : 100;
        const asMajor = (value: number | null) => (value === null ? t("Unavailable") : value / scale);
        const cells = sheet.addRow([
          row.currency,
          asMajor(row.net),
          asMajor(row.returned),
          asMajor(row.cost),
          asMajor(row.expenses),
          asMajor(row.profit),
          row.missing,
          asMajor(row.variance === undefined ? 0 : row.variance),
        ]);
        for (let column = 2; column <= 6; column++)
          cells.getCell(column).numFmt = scale === 1 ? "#,##0" : "#,##0.00";
      }
      sheet.columns.forEach((column) => {
        column.width = 28;
      });
      sheet.getRow(3).font = { bold: true, color: { argb: "FFFFFFFF" } };
      sheet.getRow(3).alignment = { wrapText: true, vertical: "middle" };
      sheet.getRow(3).height = 34;
      sheet.getRow(3).eachCell((cell) => {
        cell.fill = { type: "pattern", pattern: "solid", fgColor: { argb: "FF154C42" } };
      });
      sheet.views = [{ state: "frozen", ySplit: 3 }];
      const products = book.addWorksheet(t("Product margins").slice(0, 31));
      const methods = book.addWorksheet(t("Payment methods").slice(0, 31));
      for (const tab of [products, methods]) {
        tab.addRow([store, reportTitle, "Asia/Bangkok"]);
        tab.addRow([t("Sales in this period after all returns to date.")]);
        tab.addRow((tab === products
          ? ["Product", "Currency", "Units sold", "Net sales", "Estimated cost", "Gross profit", "Product ID"]
          : ["Payment method", "Currency", "Orders", "Sales", "Returns", "Net sales"]
        ).map((label) => t(label)));
        tab.columns.forEach((column) => { column.width = 27; });
        tab.getRow(3).font = { bold: true };
        tab.views = [{ state: "frozen", ySplit: 3 }];
      }
      for (const r of details.items || []) {
        const scale = r.currency === "MMK" ? 1 : 100;
        products.addRow([r.name, r.currency, r.units, r.net / scale,
          r.cost === null ? null : r.cost / scale, r.cost === null ? null : (r.net - r.cost) / scale, r.product_id]);
      }
      for (const r of details.methods || []) {
        const scale = r.currency === "MMK" ? 1 : 100;
        methods.addRow([t(tender[r.payment_method]), r.currency, r.orders, r.sold / scale, r.returned / scale, r.net / scale]);
      }
      const file = await book.xlsx.writeBuffer();
      const url = URL.createObjectURL(
        new Blob([new Uint8Array(new Uint8Array(file))], {
          type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        }),
      );
      const link = document.createElement("a");
      link.href = url;
      link.download = "ace-pos-profit-" + reportTitle + ".xlsx";
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
      message("Unable to export this workbook. Try again.");
    } finally {
      setExporting(false);
    }
  }
  const balances = data[side] || [];
  const totals = new Map<string, number>();
  for (const r of balances) totals.set(r.currency, (totals.get(r.currency) || 0) + r.due);
  return (
    <section className="accounts buying">
      {status && <p role="status">{t(status)}</p>}
      {tab === "Customers" && (
        <div className="columns">
          <form onChangeCapture={trackDraft} className="sheet" key={edit?.id || "new"} onSubmit={(e) => submit(e, "customer")}>
            <h3>{edit ? t("Edit customer") : t("New customer")}</h3>
            <label>
              {t("Customer name")}
              <input required name="name" maxLength={100} defaultValue={edit?.name} />
            </label>
            <label>
              {t("Phone")}
              <input
                type="tel"
                required
                name="phone"
                pattern="[+]?[0-9]{5,20}"
                placeholder={t("Digits with optional +")}
                defaultValue={edit?.phone}
              />
            </label>
            <label>
              <input name="active" type="checkbox" defaultChecked={edit?.active ?? true} />{" "}
              {t("Available at checkout")}
            </label>
            <button className="action">{t("Save customer")}</button>{" "}
            {edit && (
              <button type="button" onClick={() => select(undefined)}>
                {t("Cancel")}
              </button>
            )}
          </form>
          <div className="sheet">
            <h3>
              {t("Customer directory ·")}
              {data.customers?.length}
            </h3>
            {search}
            {data.customers
              ?.filter((c) => matches(c.name + " " + c.phone))
              .map((c) => (
                <button
                  key={c.id}
                  className="row"
                  onClick={() => {
                    if (c.id !== edit?.id && !canLeave()) return;
                    select(c);
                    message("");
                  }}
                >
                  <span>
                    {c.name}
                    <small>{c.phone}</small>
                  </span>
                  {c.active ? t("Edit") : t("Inactive · Edit")} ›
                </button>
              ))}
          </div>
        </div>
      )}
      {tab === "Promotions" && (
        <div className="columns">
          <form onChangeCapture={trackDraft} className="sheet" onSubmit={(e) => submit(e, "promotion")}>
            <h3>{t("New promotion")}</h3>
            <label>
              {t("Code")}
              <input name="code" required maxLength={32} placeholder="WEEKEND10" />
            </label>
            <label>
              {t("Discount (%)")}
              <input name="percent" required type="number" min={1} max={99} />
            </label>
            <p>{t("One promotion per sale. The discount applies to the entire basket.")}</p>
            <button className="action">{t("Create promotion")}</button>
          </form>
          <div className="sheet">
            <h3>{t("Branch promotions")}</h3>
            {!data.promotions?.length && <p>{t("No promotions yet.")}</p>}
            {data.promotions?.map((p) => (
              <div className="row" key={p.id}>
                <span>
                  {p.code} · {p.percent}%
                </span>
                <button
                  onClick={() =>
                    save({ kind: "promotion", id: p.id, active: !p.active }, () =>
                      message("Promotion updated."),
                    )
                  }
                >
                  {p.active ? t("Disable") : t("Enable")}
                </button>
              </div>
            ))}
          </div>
        </div>
      )}
      {tab === "Balances" && (
        <div className="columns">
          <div className="sheet">
            <button
              className={side === "collection" ? "action" : ""}
              onClick={() => {
                if (side !== "collection" && !canLeave()) return;
                switchSide("collection");
                filter("");
              }}
            >
              {t("Customers")}
            </button>{" "}
            <button
              className={side === "payment" ? "action" : ""}
              onClick={() => {
                if (side !== "payment" && !canLeave()) return;
                switchSide("payment");
                filter("");
              }}
            >
              {t("Suppliers")}
            </button>
            <h3>
              {side === "collection" ? t("To collect") : t("To pay")} ·{" "}
              {[...totals].map(([c, n]) => money(n, c)).join(" · ") || "No balance"}
            </h3>
            {search}
            {balances
              .filter((r) =>
                matches(
                  r.party +
                    " " +
                    (r.invoice || r.id) +
                    " " +
                    (data.customers?.find((c) => c.id === r.customer_id)?.phone || ""),
                ),
              )
              .map((r) => (
                <details key={r.id + "-" + r.due}>
                  <summary>
                    {r.party} · <b>{money(r.due, r.currency)}</b>
                    <small>
                      {r.invoice || "#" + r.id.slice(-8)} · {date(r.created_at)}
                    </small>
                  </summary>
                  <form onChangeCapture={trackDraft} onSubmit={(e) => submit(e, side, r)}>
                    <label>
                      {t("Amount")} ({r.currency})
                      <input
                        type="number"
                        name="amount"
                        required
                        min={step(r.currency)}
                        step={step(r.currency)}
                        max={decimal(r.due, r.currency)}
                        defaultValue={decimal(r.due, r.currency)}
                      />
                    </label>
                    <label>
                      {t("Reference")}
                      <input
                        name="note"
                        required
                        maxLength={100}
                        defaultValue={(r.party + " · " + (r.invoice || r.id.slice(-8))).slice(0, 100)}
                      />
                    </label>
                    <button className="action">
                      {side === "collection" ? t("Record collection") : t("Record payment")}
                    </button>
                  </form>
                </details>
              ))}
          </div>
          <div className="sheet">
            <h3>{t("Recent activity")}</h3>
            {!data.entries?.length && <p>{t("No payments, refunds or expenses yet.")}</p>}
            {data.entries?.map((r) => (
              <div className="row" key={r.id}>
                <span>
                  {t(r.kind.charAt(0).toUpperCase() + r.kind.slice(1))} · {r.note}
                  <small>
                    {date(r.created_at)} · {r.actor} · {(r.sale_id || r.purchase_id)?.slice(-8)}
                  </small>
                </span>
                {money(r.amount, r.currency)}
              </div>
            ))}
          </div>
        </div>
      )}
      {tab === "Profit" && (
        <div className="columns profit-layout">
          <div className="sheet">
            <h3>{t("Estimated profit & loss")}</h3>
            <form onSubmit={report} onChange={() => show(undefined)}>
              <label>
                {t("Period")}
                <select name="period" disabled={loading}>
                  <option value="day">{t("Day")}</option>
                  <option value="month">{t("Month containing date")}</option>
                </select>
              </label>
              <label>
                {t("Date in Bangkok")}
                <input
                  type="date"
                  required
                  name="day"
                  disabled={loading}
                  defaultValue={new Date().toLocaleDateString("sv-SE", { timeZone: "Asia/Bangkok" })}
                />
              </label>
              <button className="action" disabled={loading}>
                {t("Run report")}
              </button>
            </form>
            {summary && (
              <div className="report-actions">
                <button disabled={exporting} onClick={downloadReport}>
                  {exporting ? t("Preparing…") : t("Download Excel")}
                </button>{" "}
                <button onClick={() => window.print()}>{t("Print / Save PDF")}</button>
              </div>
            )}
            {summary && (
              <section className="profit-export">
                <header>
                  <h3>{t("Estimated profit & loss")}</h3>
                  <p>
                    {store} · {reportTitle} · Asia/Bangkok
                  </p>
                </header>
                <div className="report-summary">
                  {summary?.length === 0 && <p>{t("No transactions for this period.")}</p>}
                  {summary?.map((r) => (
                    <div key={r.currency}>
                      <h3>{r.currency}</h3>
                      {(
                        [
                          ["Sales after returns", r.net],
                          ["Returns included", r.returned],
                          ["Estimated cost of goods", r.cost],
                          ["Expenses", r.expenses],
                          ["Supplier return variance", r.variance === undefined ? 0 : r.variance],
                          ["Estimated profit", r.profit],
                        ] as const
                      ).map(([label, n]) => (
                        <div className="row" key={label}>
                          <span>{t(label)}</span>
                          {n === null ? t("Unavailable") : money(n, r.currency)}
                        </div>
                      ))}
                      {!!r.missing && (
                        <p>
                          {t("Missing purchase costs for {count} sale or return entries.", {
                            count: r.missing,
                          })}
                        </p>
                      )}
                    </div>
                  ))}
                  <p>{t("New sales use weighted average cost. The summary records returns on the return date.")}</p>
                </div>
                {!!details.methods?.length && (
                  <div className="report-detail">
                    <h3>{t("Payment methods")}</h3>
                    <p>{t("Sales in this period after all returns to date.")}</p>
                    {details.methods.map((r) => (
                      <div className="row" key={r.currency + r.payment_method}>
                        <span><b>{t(tender[r.payment_method])} · {r.orders} {t("Orders")}</b>
                          <small>{t("Sales")} {money(r.sold, r.currency)} · {t("Returns")} {money(r.returned, r.currency)}</small>
                        </span>
                        <strong>{money(r.net, r.currency)}</strong>
                      </div>
                    ))}
                    <h3>{t("Product margins")}</h3>
                    {details.items?.map((r) => (
                      <div className="row" key={r.currency + r.product_id}>
                        <span><b>{r.name} × {r.units}</b>
                          <small>{t("Net sales")} {money(r.net, r.currency)} · {t("Estimated cost")} {r.cost === null ? "—" : money(r.cost, r.currency)}</small>
                        </span>
                        <span><small>{t("Gross profit")}</small>
                          <strong>{r.cost === null ? t("Unavailable") : money(r.net - r.cost, r.currency)}</strong>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </section>
            )}
          </div>
          <form onChangeCapture={trackDraft} className="sheet" onSubmit={(e) => submit(e, "expense")}>
            <h3>{t("Record expense")}</h3>
            <label>
              {t("Unique reference and description")}
              <input required name="note" maxLength={100} placeholder={t("Rent · 2026-12")} />
            </label>
            <label>
              {t("Amount")} ({currency})
              <input name="amount" type="number" required step={step(currency)} min={step(currency)} />
            </label>
            <button className="action">{t("Save expense")}</button>
          </form>
        </div>
      )}
    </section>
  );
}
