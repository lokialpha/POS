import { useEffect, useMemo, useRef, useSyncExternalStore, type ReactNode } from "react";
import { decimal, formatMoney } from "./business";
import { useLanguage } from "./language";
import { Mark } from "./ornaments";

const notes: Record<string, number[]> = {
  THB: [20, 50, 100, 500, 1000],
  USD: [1, 5, 10, 20, 50, 100],
  MMK: [500, 1000, 2000, 5000, 10000],
};

export function QuickCash({ currency, received, tender }: {
  currency: string;
  received: number;
  tender: (value: string) => void;
}) {
  const { t } = useLanguage();
  return (
    <div className="note-keys" role="group" aria-label={t("Quick cash")}>
      {notes[currency]?.map((note) => {
        const minor = note * (currency === "MMK" ? 1 : 100);
        const next = received + minor;
        return (
          <button
            key={note}
            type="button"
            aria-label={t("Add {amount}", { amount: formatMoney(minor, currency) })}
            disabled={!Number.isSafeInteger(next) || received < 0 || next > 99999999999999}
            onClick={() => tender(decimal(next, currency))}
          >
            +{note.toLocaleString("en-US")}
          </button>
        );
      })}
    </div>
  );
}

const narrow = "(max-width: 759px)";
function subscribe(notify: () => void) {
  const media = window.matchMedia(narrow);
  media.addEventListener("change", notify);
  return () => media.removeEventListener("change", notify);
}

export function CheckoutPanel({ children, count, total }: {
  children: ReactNode;
  count: number;
  total: string;
}) {
  const { t } = useLanguage();
  const mobile = useSyncExternalStore(subscribe, () => window.matchMedia(narrow).matches, () => false);
  const modal = useRef<HTMLDialogElement>(null);
  const checkout = <aside className="sheet checkout" id="ace-cart">{children}</aside>;
  if (!mobile) return checkout;
  if (!count) return null;
  return (
    <>
      <button className="mobile-cart" aria-haspopup="dialog" onClick={() => modal.current?.showModal()}>
        <span><Mark name="Basket" /> {t("View cart")} · {count}</span>
        <strong>{total} ›</strong>
      </button>
      <dialog ref={modal} className="checkout-dialog" aria-label={t("Current sale")}>
        <button className="cart-back" onClick={() => modal.current?.close()}>← {t("Back to products")}</button>
        {checkout}
      </dialog>
    </>
  );
}

export function BasketIllustration() {
  return (
    <svg viewBox="0 0 160 126" width="144" fill="none" aria-hidden="true">
      <circle cx="80" cy="61" r="54" fill="#eef5ec" />
      <ellipse cx="80" cy="107" rx="50" ry="5" fill="#dceae2" />
      <g strokeWidth="3" strokeLinecap="round" strokeLinejoin="round">
        <path d="M35 53h90l-11 44q-1 7-10 7H56q-9 0-10-7Z" fill="#fff8df" stroke="#247364" />
        <path d="M47 95h67l-1 4q-2 4-8 4H56q-7 0-8-4Z" fill="#f0cd84" />
        <path d="m57 71 4 19m12-19 1 19m13-19-1 19m17-19-4 19" stroke="#d69e44" />
        <rect x="30" y="49" width="100" height="13" rx="6" fill="#a7d9bf" stroke="#247364" />
        <path d="M54 53 72 25m34 28L88 25" stroke="#247364" strokeWidth="6" />
        <path d="M34 19v14m-7-7h14m88-13v10m-5-5h10m1 56v10m-5-5h10" stroke="#ddad55" />
        <path d="M17 86h11m-5-5v10" stroke="#68a190" />
      </g>
    </svg>
  );
}

export type HeldSale = {
  id: string;
  time: number;
  currency: string;
  items: { id: string; qty: number; price: number }[];
  customer: string;
  promotion: string;
  discount: number;
};

const changed = "ace-holds-change";
function subscribeHolds(notify: () => void) {
  window.addEventListener(changed, notify);
  window.addEventListener("storage", notify);
  return () => {
    window.removeEventListener(changed, notify);
    window.removeEventListener("storage", notify);
  };
}
function decode(raw: string | null): HeldSale[] {
  const rows: HeldSale[] = JSON.parse(raw ?? "[]");
  if (!Array.isArray(rows) || rows.length > 20 ||
      new Set(rows.map((row) => row.id)).size !== rows.length || rows.some((row) =>
    !row || typeof row.id !== "string" || !row.id || !Number.isFinite(new Date(row.time).getTime()) ||
    !Object.hasOwn(notes, row.currency) || !Number.isSafeInteger(row.discount) || row.discount < 0 ||
    typeof row.customer !== "string" || typeof row.promotion !== "string" ||
    !Array.isArray(row.items) || !row.items.length || row.items.length > 100 ||
    new Set(row.items.map((line) => line.id)).size !== row.items.length ||
    row.items.some((line) => typeof line.id !== "string" ||
      !Number.isInteger(line.qty) || line.qty <= 0 || line.qty > 9999 ||
      !Number.isSafeInteger(line.price) || line.price <= 0 || line.price > 100000000)
  )) throw new Error("Invalid held sales");
  return rows;
}

// All mutations run inside the register's Web Lock. Never overwrite unreadable drafts.
export function useHeldSales(key: string) {
  const raw = useSyncExternalStore(subscribeHolds, () => {
    try { return localStorage.getItem(key) ?? "[]"; } catch { return null; }
  }, () => "[]");
  const rows = useMemo(() => {
    try { return raw === null ? null : decode(raw); } catch { return null; }
  }, [raw]);
  return {
    rows,
    read: () => decode(localStorage.getItem(key)),
    write(next: HeldSale[]) {
      if (next.length) localStorage.setItem(key, JSON.stringify(next));
      else localStorage.removeItem(key);
      window.dispatchEvent(new Event(changed));
    },
  };
}

export function HeldList({ rows, name, close, resume, discard, canResume, busy, message }: {
  rows: HeldSale[];
  name: (id: string) => string;
  close: () => void;
  resume: (id: string) => void;
  discard: (id: string) => void;
  canResume: boolean;
  busy: boolean;
  message: string;
}) {
  const { t, language } = useLanguage();
  const modal = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    const dialog = modal.current!;
    dialog.showModal();
    return () => dialog.close();
  }, []);
  return (
    <dialog className="held-dialog" ref={modal} aria-labelledby="held-title"
      onCancel={(event) => { event.preventDefault(); if (!busy) close(); }}>
      <div className="held-title">
        <h2 id="held-title">{t("Held sales")} · {rows.length}</h2>
        <button onClick={close} disabled={busy} aria-label={t("Close")}>×</button>
      </div>
      <p>{t("Held on this browser. Stock is not reserved.")}</p>
      {!rows.length && <p>{t("This held sale was already handled in another tab.")}</p>}
      {rows.length > 0 && !canResume && <p>{t("Finish or hold your current sale before resuming.")}</p>}
      {message && <p role="alert">{t(message)}</p>}
      {rows.map((row) => (
        <article key={row.id}>
          <div className="held-title">
            <time>{new Date(row.time).toLocaleString(language, { timeZone: "Asia/Bangkok", dateStyle: "short", timeStyle: "short" })}</time>
            <strong>{formatMoney(row.items.reduce((n, x) => n + x.qty * x.price, 0) - row.discount, row.currency)}</strong>
          </div>
          <p>{row.items.map((line) => name(line.id) + " × " + line.qty).join(" · ")}</p>
          <div className="held-actions">
            <button disabled={busy} onClick={() => discard(row.id)}>{t("Discard")}</button>
            <button className="action" disabled={!canResume || busy} onClick={() => resume(row.id)}>
              {t("Resume sale")}
            </button>
          </div>
        </article>
      ))}
    </dialog>
  );
}
