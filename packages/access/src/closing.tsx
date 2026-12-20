import { useRef, useState, type FormEvent } from "react";
import { amount, formatMoney } from "./business";
import { useLanguage } from "./language";
import { SessionError, type session } from "./session";

type Movement =
  | "cash"
  | "qr"
  | "bank"
  | "refund_cash"
  | "refund_qr"
  | "refund_bank"
  | "collection"
  | "payment"
  | "expense"
  | "supplier_refunds"
  | "purchases";
type Close = {
  id: string;
  actor: string;
  opening: number;
  adjustment: number;
  counted: number;
  expected: number;
  note: string;
  created_at: string;
  changed: boolean;
};
type Snapshot = { totals: Record<Movement, number>; token: string; history: Close[] };
type Selection = { day: string; currency: string };

export function Closing({
  client,
  branch,
  currency,
  onBusy,
}: {
  onBusy: (busy: boolean) => void;
  client: ReturnType<typeof session>;
  branch: string;
  currency: string;
}) {
  const { language, t } = useLanguage();
  const [busy, setBusy] = useState(false);
  function wait(value: boolean) {
    setBusy(value);
    onBusy(value);
  }
  const [error, warn] = useState("");
  const [saved, report] = useState(false);
  const [snapshot, show] = useState<Snapshot & Selection>();
  const [opening, setOpening] = useState("0");
  const [cashIn, setCashIn] = useState("0");
  const [cashOut, setCashOut] = useState("0");
  const [counted, setCounted] = useState("");
  const [note, setNote] = useState("");
  const retry = useRef<{ key: string; id: string } | null>(null);
  const today = new Date().toLocaleDateString("sv-SE", { timeZone: "Asia/Bangkok" });
  const [selection, setSelection] = useState<Selection>(() => ({ day: today, currency }));
  const [draftChanged, setDraftChanged] = useState(false);
  const unit = snapshot?.currency ?? selection.currency;
  const step = unit === "MMK" ? 1 : 0.01;
  const money = (value: number) => formatMoney(value, unit);
  const adjust = amount(cashIn || "0", unit) - amount(cashOut || "0", unit);
  const open = amount(opening, unit);
  const actual = amount(counted, unit);
  const expected = open + (snapshot?.totals.cash ?? 0) - (snapshot?.totals.refund_cash ?? 0) + adjust;
  const valid =
    [open, actual, adjust, expected].every(Number.isSafeInteger) &&
    open >= 0 &&
    actual >= 0 &&
    (adjust === 0 || !!note.trim());

  function changeSelection(next: Selection) {
    if (next.day === selection.day && next.currency === selection.currency) return;
    if (
      draftChanged &&
      !confirm(t("Discard the unsaved cash count and change the closing date or currency?"))
    )
      return;
    setSelection(next);
    show(undefined);
    setOpening("0");
    setCashIn("0");
    setCashOut("0");
    setCounted("");
    setNote("");
    setDraftChanged(false);
    retry.current = null;
    report(false);
    warn("");
  }

  async function fetchClose(selection: Selection) {
    const result = await client.request<Snapshot>(
      "/closing?" + new URLSearchParams({ branch, ...selection }),
    );
    show({ ...result, ...selection });
  }

  async function load(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    wait(true);
    warn("");
    report(false);
    try {
      await fetchClose(selection);
    } catch {
      show(undefined);
      warn("Unable to load this report. Refresh and try again.");
    } finally {
      wait(false);
    }
  }

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!snapshot || !valid || busy) return;
    const { day, currency, token } = snapshot;
    const payload = {
      branch,
      day,
      currency,
      token,
      opening: open,
      counted: actual,
      adjustment: adjust,
      note: note.trim(),
    };
    const key = JSON.stringify(payload);
    if (retry.current?.key !== key) retry.current = { key, id: crypto.randomUUID() };
    wait(true);
    warn("");
    report(false);
    try {
      await client.request("/closing", { ...payload, request_id: retry.current.id });
      report(true);
      setCounted("");
      setDraftChanged(false);
      retry.current = null;
      try {
        await fetchClose({ day, currency });
      } catch {
        warn("Closing saved. Reload to view the updated history.");
      }
    } catch (error) {
      warn(
        error instanceof SessionError && error.status === 409
          ? "Transactions changed. Reload the closing totals before saving."
          : "Check the closing history before retrying.",
      );
    } finally {
      wait(false);
    }
  }

  const movement = (label: string, value: number) => (
    <div className="row">
      <span>{t(label)}</span>
      <strong>{money(value)}</strong>
    </div>
  );

  return (
    <section className="desk-closing buying">
      <form className="sheet closing-filters" onSubmit={load}>
        <label>
          {t("Date in Bangkok")}
          <input
            type="date"
            name="day"
            max={today}
            value={selection.day}
            onChange={(e) => changeSelection({ ...selection, day: e.target.value })}
            disabled={busy}
            required
          />
        </label>
        <label>
          {t("Currency")}
          <select
            name="currency"
            value={selection.currency}
            onChange={(e) => changeSelection({ ...selection, currency: e.target.value })}
            disabled={busy}
          >
            <option>MMK</option>
            <option>THB</option>
            <option>USD</option>
          </select>
        </label>
        <button className="action" disabled={busy}>
          {t("Load closing totals")}
        </button>
      </form>
      {error && <p role="alert">{t(error)}</p>}
      {saved && <p role="status">{t("Closing saved.")}</p>}
      {snapshot && (
        <>
          <div className="columns">
            <div className="sheet">
              <h3>
                {t("Recorded payments")} · {snapshot.day} · {unit}
              </h3>
              {movement("Cash received", snapshot.totals.cash)}
              {movement("Cash refunds", snapshot.totals.refund_cash)}
              {movement("QR after refunds", snapshot.totals.qr - snapshot.totals.refund_qr)}
              {movement("Bank transfer after refunds", snapshot.totals.bank - snapshot.totals.refund_bank)}
              <details>
                <summary>{t("Other movements to review")}</summary>
                <p>{t("Add only cash paid into or taken from this drawer as adjustments.")}</p>
                {movement("Customer collections", snapshot.totals.collection)}
                {movement("Supplier payments", snapshot.totals.payment)}
                {movement("Amount paid at purchase", snapshot.totals.purchases)}
                {movement("Supplier refunds", snapshot.totals.supplier_refunds ?? 0)}
                {movement("Expenses", snapshot.totals.expense)}
              </details>
            </div>
            <form
              className="sheet"
              data-unsaved={draftChanged || undefined}
              onSubmit={save}
              onChange={() => {
                setDraftChanged(true);
                report(false);
              }}
            >
              <h3>{t("Count cash drawer")}</h3>
              <div className="close-inputs">
                {[
                  ["Opening cash", opening, setOpening, true],
                  ["Counted cash", counted, setCounted, true],
                  ["Other cash in", cashIn, setCashIn, false],
                  ["Other cash out", cashOut, setCashOut, false],
                ].map(([label, value, set, required]) => (
                  <label key={String(label)}>
                    {t(String(label))}
                    <input
                      type="number"
                      min={0}
                      step={step}
                      required={Boolean(required)}
                      disabled={busy}
                      value={String(value)}
                      onChange={(e) => (set as (value: string) => void)(e.target.value)}
                    />
                  </label>
                ))}
              </div>
              <label>
                {t("Closing note")}
                <input
                  maxLength={200}
                  required={adjust !== 0}
                  value={note}
                  disabled={busy}
                  onChange={(e) => setNote(e.target.value)}
                />
              </label>
              {Number.isSafeInteger(expected) && movement("Expected cash", expected)}
              {valid && (
                <div className="closing-difference">{movement("Cash difference", actual - expected)}</div>
              )}
              <button className="action" disabled={!valid || busy}>
                {t("Save closing")}
              </button>
            </form>
          </div>
          <div className="sheet closing-history">
            <h3>{t("Saved closings")}</h3>
            {!snapshot.history.length && <p>{t("No saved closings for this day.")}</p>}
            {snapshot.history.map((entry) => (
              <div key={entry.id} className="row">
                <span>
                  {entry.actor} ·{" "}
                  {new Date(entry.created_at).toLocaleString(language, {
                    timeZone: "Asia/Bangkok",
                    dateStyle: "short",
                    timeStyle: "short",
                  })}
                  <small>
                    {t("Expected cash")} {money(entry.expected)} · {t("Counted cash")}{" "}
                    {money(entry.counted)}
                  </small>
                  {entry.note && <small>{entry.note}</small>}
                  {entry.changed && <small>{t("Transactions changed after this closing.")}</small>}
                </span>
                <strong>
                  {t("Cash difference")} · {money(entry.counted - entry.expected)}
                </strong>
              </div>
            ))}
          </div>
        </>
      )}
    </section>
  );
}
