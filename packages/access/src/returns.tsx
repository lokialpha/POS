import { trackDraft } from "./drafts";
import { useLanguage } from "./language";
import { useState, type FormEvent } from "react";
import { formatMoney } from "./business";

type Item = { id: string; name: string; qty: number; price: number };
type Props = {
  sale: {
    id: string;
    total: number;
    discount: number;
    currency: string;
    payment_method: string;
    returned_gross: number;
    returned_qty: string | null;
  };
  lines: Item[];
  due: number;
  save: (data: Record<string, unknown>, done: () => void) => void;
  done: (message: string) => void;
};

export function ReturnItems({ sale, lines, due, save, done }: Props) {
  const { t } = useLanguage();
  const [open, toggle] = useState(false);
  const [quantity, setQuantity] = useState<Record<string, number>>({});
  const [confirmed, confirmRefund] = useState<number | null>(null);
  function changeQuantity(next: Record<string, number>) {
    confirmRefund(null);
    setQuantity(next);
  }
  const used: Record<string, number> = JSON.parse(sale.returned_qty || "{}");
  const available = lines
    .map((line) => ({ ...line, qty: line.qty - (used[line.id] || 0) }))
    .filter((line) => line.qty > 0);
  const items = available.flatMap((line) =>
    quantity[line.id] ? [{ id: line.id, qty: quantity[line.id] }] : [],
  );
  const valid =
    items.length > 0 &&
    available.every((line) => {
      const qty = quantity[line.id] || 0;
      return Number.isInteger(qty) && qty >= 0 && qty <= line.qty;
    });
  const selectedGross = available.reduce((sum, line) => sum + line.price * (quantity[line.id] || 0), 0);
  const gross = BigInt(sale.total + sale.discount);
  const valueAt = (n: number) => Number((BigInt(n) * BigInt(sale.total) + gross / BigInt(2)) / gross);
  const value = valid ? valueAt(sale.returned_gross + selectedGross) - valueAt(sale.returned_gross) : 0;
  const refund = Math.max(0, value - due);
  const money = (value: number) => formatMoney(value, sale.currency);
  const external = sale.payment_method !== "cash";
  const requiresConfirmation = external && refund > 0;
  const canSubmit = valid && (!requiresConfirmation || confirmed === refund);
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    if (!canSubmit) return;
    save(
      {
        id: sale.id,
        kind: "refund",
        currency: sale.currency,
        note: data.get("note"),
        amount: refund,
        ...(requiresConfirmation ? { confirmed_refund: confirmed } : {}),
        expected_gross: sale.returned_gross,
        items,
      },
      () =>
        done(
          refund ? t("Return recorded · Refund {amount}", { amount: money(refund) }) : t("Return recorded"),
        ),
    );
  }
  if (!open)
    return (
      <button className="return-controls" onClick={() => toggle(true)}>
        {t("Return items")}
      </button>
    );
  return (
    <form onChangeCapture={trackDraft} data-unsaved={items.length > 0 || undefined} className="return-controls return-form" aria-label={t("Return items")} onSubmit={submit}>
      <h3>{t("Return items")}</h3>
      <button
        type="button"
        onClick={() => changeQuantity(Object.fromEntries(available.map((line) => [line.id, line.qty])))}
      >
        {t("Select all remaining")}
      </button>
      {available.map((line) => (
        <label key={line.id}>
          {line.name} · {line.qty} {t("remaining")}
          <input
            type="number"
            min={0}
            max={line.qty}
            step={1}
            value={quantity[line.id] ?? 0}
            onChange={(event) => changeQuantity({ ...quantity, [line.id]: Number(event.target.value) })}
          />
        </label>
      ))}
      <label>
        {t("Reason")}
        <input name="note" required maxLength={100} />
      </label>
      <p>
        {t("Balance reduction")}
        {money(Math.min(due, value))} {t("· Refund")}
        {money(refund)}
      </p>
      {requiresConfirmation && (
        <label className="return-confirm">
          <input
            type="checkbox"
            name="external"
            checked={confirmed === refund}
            onChange={(event) => confirmRefund(event.target.checked ? refund : null)}
            required
          />{" "}
          {t("I confirmed the refund with the payment provider")} · {money(refund)}
        </label>
      )}
      <button className="action" disabled={!canSubmit}>
        {t("Record return")}
      </button>{" "}
      <button type="button" onClick={() => { changeQuantity({}); toggle(false); }}>
        {t("Cancel")}
      </button>
    </form>
  );
}
