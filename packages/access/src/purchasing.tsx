import { ReturnPurchase, type OperationsData } from "./branch-operations";
import { trackDraft } from "./drafts";
import { useLanguage } from "./language";
import { useState, type FormEvent } from "react";
import { amount, formatMoney } from "./business";

type Supplier = {
  id: string;
  name: string;
  phone: string | null;
  address: string | null;
  revision: number;
  active: boolean;
};
export type Receipt = {
  id: string;
  invoice: string;
  supplier_name: string;
  currency: string;
  total: number;
  unpaid: number;
  created_at: string;
  actor: string;
  lines: string;
};
export type BuyingData = { suppliers?: Supplier[]; purchases?: Receipt[] };
export type Save = (path: string, body: Record<string, unknown>, complete: (duplicate: boolean) => void) => void;
type Product = { id: string; name: string; barcode: string; stock: number };
const blank = () => ({ id: "", qty: "1", cost: "" });

export function Suppliers({ suppliers = [], save, canLeave }: {
  suppliers?: Supplier[];
  save: Save;
  canLeave: () => boolean;
}) {
  const { t } = useLanguage();
  const [editing, edit] = useState<Supplier>();
  const [status, report] = useState("");
  function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const data = new FormData(form);
    report("");
    save(
      "/suppliers",
      {
        id: editing?.id,
        revision: editing?.revision,
        name: data.get("name"),
        phone: data.get("phone"),
        address: data.get("address"),
        active: data.has("active"),
      },
      () => {
        report("Supplier saved.");
        edit(undefined);
        form.reset();
      },
    );
  }
  return (
    <div className="columns buying">
      <form onChangeCapture={trackDraft} className="sheet" key={editing?.id || "new"} onSubmit={submit}>
        <h3>{editing ? t("Edit supplier") : t("New supplier")}</h3>
        <label>
          {t("Supplier name")}
          <input name="name" maxLength={100} required defaultValue={editing?.name} />
        </label>
        <label>
          {t("Phone")}
          <input name="phone" maxLength={40} type="tel" defaultValue={editing?.phone || ""} />
        </label>
        <label>
          {t("Address")}
          <input name="address" maxLength={200} defaultValue={editing?.address || ""} />
        </label>
        <label>
          <input name="active" type="checkbox" defaultChecked={editing?.active ?? true} />{" "}
          {t("Available for purchases")}
        </label>
        <button className="action">{t("Save supplier")}</button>{" "}
        {editing && (
          <button type="button" onClick={() => edit(undefined)}>
            {t("Cancel")}
          </button>
        )}
        {status && <p role="status">{t(status)}</p>}
      </form>
      <div className="sheet">
        <h3>
          {t("Branch suppliers ·")}
          {suppliers.length}
        </h3>
        {!suppliers.length && <p>{t("Add a supplier to start receiving stock.")}</p>}
        {suppliers.map((s) => (
          <button
            key={s.id}
            className="row"
            onClick={() => {
              if (s.id !== editing?.id && !canLeave()) return;
              edit(s);
              report("");
            }}
          >
            <span>
              {s.name}
              <small>{[s.phone, s.address].filter(Boolean).join(" · ")}</small>
            </span>
            {s.active ? t("Edit") : t("Inactive · Edit")} ›
          </button>
        ))}
      </div>
    </div>
  );
}

export function Purchases({
  suppliers = [],
  purchases = [],
  returns,
  balances,
  products,
  currency,
  save,
  openSuppliers,
}: BuyingData & {
  products: Product[]; currency: string; save: Save; openSuppliers: () => void;
  returns?: OperationsData["supplier_returns"]; balances?: { id: string; due: number }[];
}) {
  const { t } = useLanguage();
  const [lines, set] = useState([blank()]);
  const [status, report] = useState("");
  const active = suppliers.filter((s) => s.active);
  const money = (n: number) => formatMoney(n, currency);
  const items = lines.map((l) => ({ id: l.id, qty: Number(l.qty), cost: amount(l.cost, currency) }));
  const total = items.reduce((sum, l) => sum + (l.cost || 0) * l.qty, 0);
  const step = currency === "MMK" ? 1 : 0.01;
  function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const data = new FormData(form);
    const unpaid = amount(String(data.get("unpaid") || "0"), currency);
    if (!Number.isSafeInteger(unpaid) || unpaid > total || unpaid < 0)
      return report("Check the unpaid balance.");
    const invoice = String(data.get("invoice")).trim();
    if (!invoice || items.some((l) => !Number.isSafeInteger(l.cost) || l.cost < 1))
      return report("Check invoice number and unit costs.");
    if (
      !confirm(
        t(
          "Receive {qty} units for {total} on invoice {invoice} with {unpaid} unpaid? This adds stock immediately.",
          {
            qty: items.reduce((n, line) => n + line.qty, 0),
            total: money(total),
            invoice,
            unpaid: money(unpaid),
          },
        ),
      )
    )
      return;
    report("");
    save(
      "/purchases",
      { unpaid, invoice, currency, supplier_id: data.get("supplier"), items },
      (duplicate) => {
        form.reset();
        set([blank()]);
        report(
          duplicate
            ? "Invoice already received. Stock unchanged."
            : t("Stock received · ") + invoice + " · " + money(total),
        );
      },
    );
  }
  return (
    <div className="columns buying">
      <form onChangeCapture={trackDraft} className="sheet" onSubmit={submit} onChange={() => report("")}>
        <h3>{t("Receive stock")}</h3>
        {!active.length ? (
          <>
            <p>{t("Choose an active supplier before receiving stock.")}</p>
            <button type="button" onClick={openSuppliers}>
              {t("Manage suppliers")}
            </button>
          </>
        ) : !products.length ? (
          <p>{t("Add products to this branch first.")}</p>
        ) : (
          <>
            <label>
              {t("Supplier")}
              <select name="supplier" required defaultValue="">
                <option value="" disabled>
                  {t("Choose supplier")}
                </option>
                {active.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
            </label>
            <label>
              {t("Invoice number")}
              <input name="invoice" maxLength={64} required placeholder="INV-001" />
            </label>
            <small>
              {t(
                "Use a unique reference per supplier. Letters, numbers, dots, slashes, hyphens and underscores only.",
              )}
            </small>
            {lines.map((l, i) => {
              const update = (patch: Partial<typeof l>) =>
                set(lines.map((v, j) => (i === j ? { ...v, ...patch } : v)));
              return (
                <div className="purchase-line" key={i}>
                  <label>
                    {t("Product")}
                    {i + 1}
                    <select required value={l.id} onChange={(e) => update({ id: e.target.value })}>
                      <option value="" disabled>
                        {t("Select product")}
                      </option>
                      {products.map((p) => (
                        <option
                          key={p.id}
                          value={p.id}
                          disabled={lines.some((a, j) => i !== j && a.id === p.id)}
                        >
                          {p.name} · {p.barcode} · {p.stock} {t("in stock")}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label>
                    {t("Quantity")}
                    <input
                      type="number"
                      required
                      min={1}
                      max={100000}
                      value={l.qty}
                      onChange={(e) => update({ qty: e.target.value })}
                    />
                  </label>
                  <label>
                    {t("Unit cost")} ({currency})
                    <input
                      type="number"
                      required
                      min={step}
                      step={step}
                      max={100000000 * step}
                      value={l.cost}
                      onChange={(e) => update({ cost: e.target.value })}
                    />
                  </label>
                  <div className="row">
                    <span>{money((items[i].cost || 0) * items[i].qty)}</span>
                    {lines.length > 1 && (
                      <button type="button" onClick={() => set(lines.filter((_, j) => i !== j))}>
                        {t("Remove")}
                      </button>
                    )}
                  </div>
                </div>
              );
            })}
            <button
              type="button"
              disabled={lines.length >= Math.min(100, products.length)}
              onClick={() => set([...lines, blank()])}
            >
              {t("+ Add line")}
            </button>
            <div className="row">
              <span>{t("Purchase total")}</span>
              <strong>{money(total)}</strong>
            </div>
            <label>
              {t("Unpaid to supplier")} ({currency})
              <input name="unpaid" type="number" min={0} step={step} defaultValue="0" />
            </label>
            <button className="action">{t("Confirm stock in")}</button>
          </>
        )}
        {status && <p role="status">{t(status)}</p>}
      </form>
      <div className="sheet">
        <h3>{t("Recent purchases")}</h3>
        {!purchases.length && <p>{t("Received invoices will appear here.")}</p>}
        {purchases.map((p) => (
          <details key={p.id}>
            <summary>
              <b>
                {p.supplier_name} · {p.invoice}
              </b>{" "}
              · {formatMoney(p.total, p.currency)}{" "}
              {p.unpaid > 0 && (
                <small>
                  {t("Initially unpaid ·")}
                  {formatMoney(p.unpaid, p.currency)}
                </small>
              )}
              <small>
                {new Date(p.created_at).toLocaleString("en-GB", { timeZone: "Asia/Bangkok" })} · {p.actor}
              </small>
            </summary>
            {(
              JSON.parse(p.lines) as {
                id: string;
                name: string;
                qty: number;
                cost: number;
                barcode: string;
              }[]
            ).map((l) => (
              <div key={l.id} className="row">
                <span>
                  {l.name} · {l.barcode}
                  <small>
                    {l.qty} × {formatMoney(l.cost, p.currency)}
                  </small>
                </span>
                {formatMoney(l.cost * l.qty, p.currency)}
              </div>
            ))}
            {returns && p.currency === currency && (
              <ReturnPurchase purchase={p} returns={returns.filter((r) => r.purchase_id === p.id)}
                due={balances?.find((r) => r.id === p.id)?.due ?? 0} products={products} save={save} />
            )}
          </details>
        ))}
      </div>
    </div>
  );
}
