import { useRef, useState, type FormEvent } from "react";
import { amount, formatMoney } from "./business";
import { clearDraft, trackDraft } from "./drafts";
import { useLanguage } from "./language";
import type { Receipt, Save } from "./purchasing";
import type { Shop } from "./session";

type Product = { id: string; barcode: string; name: string; revision: number; stock: number };
type Shift = {
  id: string; actor: string; currency: string; created_at: string; closed_at: string | null;
  opening: number; counted: number | null; expected: number | null; adjustment: number | null;
  cash: number; digital: number; orders: number; note: string | null;
};
type SupplierReturn = {
  purchase_id: string; product_id: string; qty: number; value: number; refund: number; credit: number;
  actor: string; note: string; created_at: string;
};
export type OperationsData = {
  shifts?: Shift[];
  values?: Record<string, number>;
  supplier_returns?: SupplierReturn[];
  transfers?: {
    id: string; branch_id: string; destination: string; barcode: string; name: string; qty: number;
    actor: string; note: string; created_at: string;
  }[];
};
const stamp = (value: string) => new Date(value).toLocaleString("en-GB", {
  timeZone: "Asia/Bangkok", dateStyle: "medium", timeStyle: "short",
});
const step = (unit: string) => unit === "MMK" ? 1 : 0.01;
const valid = (n: number) => Number.isSafeInteger(n) && Math.abs(n) <= 99999999999999;

// Preserve a request ID on an uncertain response. Reuse it only for identical fields.
function usePost(save: Save) {
  const retry = useRef<{ key: string; id: string } | null>(null);
  const [notice, setNotice] = useState("");
  function post(form: HTMLFormElement, path: string, fields: Record<string, unknown>, done: () => void) {
    const key = JSON.stringify([path, fields]);
    if (retry.current?.key !== key) retry.current = { key, id: crypto.randomUUID() };
    setNotice("");
    save(path, { ...fields, request_id: retry.current.id }, (duplicate) => {
      clearDraft(form);
      form.reset();
      retry.current = null;
      setNotice(duplicate ? "Already recorded." : "Saved successfully.");
      done();
    });
  }
  return { post, notice, onChange: () => setNotice("") };
}

export function ReturnPurchase({ purchase, returns, due, products, save }: {
  purchase: Receipt; returns: SupplierReturn[]; due: number;
  products: { id: string; stock: number }[]; save: Save;
}) {
  const { t } = useLanguage();
  const { post, notice, onChange } = usePost(save);
  const [id, choose] = useState("");
  const [count, setCount] = useState("");
  const lines: { id: string; name: string; qty: number; cost: number }[] = JSON.parse(purchase.lines);
  const used = (key: string) => returns.reduce((n, r) => n + (r.product_id === key ? r.qty : 0), 0);
  const line = lines.find((l) => l.id === id);
  const qty = Number(count);
  const returned = used(id);
  const stock = products.find((p) => p.id === id)?.stock ?? 0;
  const max = line ? Math.min(stock, line.qty - returned) : 0;
  const value = (line?.cost ?? 0) * qty;
  const credit = Math.min(due, value);
  const refund = value - credit;
  const money = (n: number) => formatMoney(n, purchase.currency);
  const ready = line && Number.isInteger(qty) && qty > 0 && qty <= max;
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!ready || !line || !confirm(t("Return {qty} × {name}? Reduce debt by {credit}. Confirm receipt of {refund}.", {
      qty, name: line.name, credit: money(credit), refund: money(refund),
    }))) return;
    post(form, "/purchase-returns", {
      purchase_id: purchase.id, product_id: id, qty, returned, due, refund, currency: purchase.currency,
      note: new FormData(form).get("note"),
    }, () => { choose(""); setCount(""); });
  }
  return (
    <div className="return-purchase">
      {returns.map((r, index) => (
        <p key={index} className="ops-record">
          <b>{t("Supplier return")} · {lines.find((l) => l.id === r.product_id)?.name} × {r.qty}</b>
          <small>{t("Debt reduction")} {money(r.credit)} · {t("Refund received")} {money(r.refund)}</small>
          <small>{stamp(r.created_at)} · {r.actor} · {r.note}</small>
        </p>
      ))}
      {notice && <p role="status">{t(notice)}</p>}
      {lines.some((l) => used(l.id) < l.qty) && (
        <form onChangeCapture={trackDraft} onChange={onChange} onSubmit={submit}>
          <h4>{t("Return to supplier")}</h4>
          <label>{t("Product")}
            <select required value={id} onChange={(e) => { choose(e.target.value); setCount(""); }}>
              <option value="">{t("Choose product")}</option>
              {lines.map((l) => <option key={l.id} value={l.id} disabled={used(l.id) >= l.qty}>
                {l.name} · {l.qty - used(l.id)}
              </option>)}
            </select>
          </label>
          {line && <>
            <label>{t("Quantity")} · {max} {t("available")}
              <input required type="number" value={count} min={1} max={max} onChange={(e) => setCount(e.target.value)} />
            </label>
            <label>{t("Reason")}<input name="note" required maxLength={120} /></label>
            <div className="ops-total">
              <span>{t("Debt reduction")} <b>{money(credit)}</b></span>
              <span>{t("Refund received")} <b>{money(refund)}</b></span>
            </div>
            <button className="action" disabled={!ready}>{t("Record supplier return")}</button>
          </>}
        </form>
      )}
    </div>
  );
}

export function StockTools({ data, products, currency, branches, branch, canLeave, save }: {
  data: OperationsData; products: Product[]; currency: string; branches: Shop[]; branch: string; canLeave: () => boolean; save: Save;
}) {
  const { t } = useLanguage();
  const { post, notice, onChange } = usePost(save);
  const [productId, choose] = useState("");
  const [search, filter] = useState("");
  const product = products.find((p) => p.id === productId);
  const money = (n: number) => formatMoney(n, currency);
  const values = data.values || {};
  const targets = branches.filter((b) => b.id !== branch && b.status === "active");
  const name = (id: string) => branches.find((b) => b.id === id)?.name || id;
  const current = product && values[product.id];
  const missing = product && product.stock > 0 && current == null;
  const rows = products.filter((p) => p.stock && (p.name + " " + p.barcode).toLowerCase().includes(search.trim().toLowerCase()));
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!product) return;
    const form = event.currentTarget;
    const fields = new FormData(form);
    const base = { product_id: product.id, revision: product.revision, currency };
    if (missing) {
      const unit = amount(String(fields.get("unit_cost")), currency);
      if (!valid(unit) || unit < 1 || unit > 100000000 || !confirm(t("Set {cost} each for {qty} units of {name}?", {
        qty: product.stock, cost: money(unit), name: product.name,
      }))) return;
      post(form, "/opening-costs", { ...base, unit_cost: unit }, () => choose(""));
    } else {
      const qty = Number(fields.get("qty"));
      const destination = String(fields.get("destination"));
      if (qty < 1 || qty > product.stock || !confirm(t("Move {qty} × {name} to {branch} now?", {
        qty, name: product.name, branch: name(destination),
      }))) return;
      post(form, "/transfers", { ...base, barcode: product.barcode, destination, qty, note: fields.get("note") }, () => choose(""));
    }
  }
  return (
    <div className="columns ops">
      <div className="sheet">
        <h3>{t("Stock value")}</h3>
        <p>{t("Weighted average at the selected branch. Enter opening costs for unpriced stock.")}</p>
        <input type="search" aria-label={t("Search products")} placeholder={t("Search products")}
          value={search} onChange={(e) => filter(e.target.value)} />
        {!rows.length && <p>{t("No matching products.")}</p>}
        <div className="value-list">
          {rows.map((p) => (
            <button type="button" key={p.id} className="row" aria-pressed={p.id === productId}
              onClick={() => {
                if (productId !== p.id && canLeave()) {
                  choose(p.id);
                  onChange();
                }
              }}>
              <span><b>{p.name}</b><small>{p.barcode} · {p.stock} {t("available")}</small></span>
              <span>{values[p.id] == null ? t("Set cost") : money(values[p.id])}</span>
            </button>
          ))}
        </div>
      </div>
      <div>
        <div className="sheet">
          <h3>{product?.name || t("Choose product")}</h3>
          {notice && <p role="status">{t(notice)}</p>}
          {product && product.stock > 0 && (
            <form className="stock-action" key={product.id} onChange={onChange} onChangeCapture={trackDraft} onSubmit={submit}>
              <small>{product.barcode} · {product.stock} {t("available")}</small>
              {missing ? <>
                <label>{t("Opening unit cost")} ({currency})
                  <input name="unit_cost" type="number" required step={step(currency)} min={step(currency)}
                    max={100000000 * step(currency)} />
                </label>
                <p>{t("Only current stock is valued. Previous receipts stay unchanged.")}</p>
                <button className="action">{t("Set cost")}</button>
              </> : <>
                <div className="ops-total">
                  <span>{t("Average unit cost")} <b>{money(Math.round(current! / product.stock))}</b></span>
                  <span>{t("Stock value")} <b>{money(current!)}</b></span>
                </div>
                {data.transfers && <>
                  <h4>{t("Stock transfer")}</h4>
                  {targets.length ? <>
                    <p>{t("Both branches need the same barcode and currency. Set the destination cost first if it has unpriced stock.")}</p>
                    <label>{t("Destination branch")}
                      <select required name="destination">
                        <option value="">—</option>
                        {targets.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                      </select>
                    </label>
                    <label>{t("Quantity")}<input type="number" name="qty" min={1} max={product.stock} required /></label>
                    <label>{t("Reason")}<input name="note" maxLength={120} required /></label>
                    <button className="action">{t("Transfer stock")}</button>
                  </> : <p>{t("A second active branch is required.")}</p>}
                </>}
              </>}
            </form>
          )}
        </div>
        {data.transfers && data.transfers.length > 0 && (
          <div className="sheet">
            <h3>{t("Recent transfers")}</h3>
            {data.transfers.map((r) => (
              <p key={r.id} className="ops-record">
                <b>{r.name} × {r.qty}</b> · {r.barcode}
                <small>{name(r.branch_id)} → {name(r.destination)}</small>
                <small>{stamp(r.created_at)} · {r.actor} · {r.note}</small>
              </p>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}

export function Shifts({ shifts, cashier, blocked, currency, save }: {
  shifts: Shift[]; cashier: boolean; blocked: boolean; currency: string; save: Save;
}) {
  const { t } = useLanguage();
  const { post, notice, onChange } = usePost(save);
  const active = cashier && shifts.find((shift) => !shift.closed_at);
  const [cash, setCash] = useState("");
  const [change, adjust] = useState("");
  const counted = amount(cash, currency);
  const adjustment = change.startsWith("-") ? -amount(change.slice(1), currency) : amount(change || "0", currency);
  const expected = active ? active.opening + active.cash + adjustment : 0;
  const money = (n: number) => Number.isSafeInteger(n) ? formatMoney(n, currency) : "—";
  const ready = valid(counted) && valid(adjustment) && counted >= 0 && (!active || Number.isSafeInteger(expected));
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!ready || blocked) return;
    const form = event.currentTarget;
    const fields = active ? {
      shift_id: active.id, orders: active.orders, counted, adjustment, note: new FormData(form).get("note"),
    } : { opening: counted };
    if (!confirm(active
      ? t("Close shift with {cash} counted and {difference} difference?", {
          cash: money(counted), difference: money(counted - expected),
        })
      : t("Open shift with {cash}?", { cash: money(counted) }))) return;
    post(form, "/shifts", { currency, ...fields }, () => { setCash(""); adjust(""); });
  }
  return (
    <div className={cashier ? "columns ops" : "ops"}>
      {cashier && (
        <div className="sheet">
          <h3>{active ? t("Close shift") : t("Open shift")}</h3>
          {notice && <p role="status">{t(notice)}</p>}
          {blocked ? <p>{t("Finish the current sale and sync offline sales before changing shifts.")}</p> : (
            <form onChangeCapture={trackDraft} onSubmit={submit} onChange={onChange}>
              {active ? <>
                <small>{stamp(active.created_at)} · {active.orders} {t("Orders")}</small>
                <div className="ops-total">
                  <span>{t("Opening cash")} <b>{money(active.opening)}</b></span>
                  <span>{t("Cash sales")} <b>{money(active.cash)}</b></span>
                  <span>{t("QR and bank")} <b>{money(active.digital)}</b></span>
                </div>
                <p>{t("Enter other drawer movements here. Use a negative amount for cash paid out, including refunds.")}</p>
                <label>{t("Cash adjustment")}
                  <input type="number" step={step(currency)} value={change} placeholder="0" onChange={(e) => adjust(e.target.value)} />
                </label>
              </> : <p>{t("Shifts are optional. Only sales posted while your shift is open are included.")}</p>}
              <label>{active ? t("Counted cash") : t("Opening cash")} ({currency})
                <input required type="number" min="0" step={step(currency)} value={cash} onChange={(e) => setCash(e.target.value)} />
              </label>
              {active && <>
                <div className="ops-total">
                  <span>{t("Expected cash")} <b>{money(expected)}</b></span>
                  <span>{t("Difference")} <b>{money(counted - expected)}</b></span>
                </div>
                <label>{t("Reason")}
                  <input name="note" maxLength={160} required={adjustment !== 0 || counted !== expected} />
                </label>
              </>}
              <button className="action" disabled={!ready}>{active ? t("Close shift") : t("Open shift")}</button>
            </form>
          )}
        </div>
      )}
      <div className="sheet">
        <h3>{t("Shift history")}</h3>
        {!shifts.length && <p>{t("No shifts yet.")}</p>}
        {shifts.map((s) => (
          <details className="ops-record" key={s.id}>
            <summary><b>{s.actor} · {s.closed_at ? t("Closed") : t("Open")}</b>
              <small>{stamp(s.created_at)} {s.closed_at && " → " + stamp(s.closed_at)}</small>
            </summary>
            <div className="ops-total">
              <span>{t("Opening cash")} <b>{formatMoney(s.opening, s.currency)}</b></span>
              <span>{t("Cash sales")} <b>{formatMoney(s.cash, s.currency)}</b></span>
              <span>{t("QR and bank")} <b>{formatMoney(s.digital, s.currency)}</b></span>
              <span>{t("Orders")} <b>{s.orders}</b></span>
              {s.counted !== null && s.expected !== null && <>
                <span>{t("Cash adjustment")} <b>{formatMoney(s.adjustment ?? 0, s.currency)}</b></span>
                <span>{t("Expected cash")} <b>{formatMoney(s.expected, s.currency)}</b></span>
                <span>{t("Counted cash")} <b>{formatMoney(s.counted, s.currency)}</b></span>
                <span>{t("Difference")} <b>{formatMoney(s.counted - s.expected, s.currency)}</b></span>
              </>}
            </div>
            {s.note}
          </details>
        ))}
      </div>
    </div>
  );
}
