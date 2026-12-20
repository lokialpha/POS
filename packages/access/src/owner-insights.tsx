import { useEffect, useMemo, useState } from "react";
import { formatMoney } from "./business";
import { useLanguage } from "./language";
import { ProductPhoto } from "./product-display";
import type { Report } from "./accounts";
import type { Sale } from "./dashboard";
import type { session } from "./session";

type Day = { date: string; rows: Report[] };
type Result = { sales: Sale[]; days?: Day[] };
type Product = { id: string; name: string; category: string };

function week() {
  const today = new Date().toLocaleDateString("sv-SE", { timeZone: "Asia/Bangkok" });
  return Array.from({ length: 7 }, (_, i) =>
    new Date(Date.parse(today) - (6 - i) * 86400000).toISOString().slice(0, 10),
  );
}

// Reuse the branch's daily profit reports, including refunds on the day of return.
// Limit concurrency and keep results while navigating within the same snapshot.
export function useWeek(client: ReturnType<typeof session>, branch: string, sales?: Sale[]) {
  const [result, setResult] = useState<Result>();
  useEffect(() => {
    if (!sales || result?.sales === sales) return;
    const controller = new AbortController();
    const { signal } = controller;
    async function load() {
      const dates = week();
      const days: Day[] = [];
      for (let i = 0; i < dates.length; i += 2) {
        const pair = await Promise.all(dates.slice(i, i + 2).map(async (date) => {
          const query = new URLSearchParams({ branch, day: date, period: "day" });
          const { rows } = await client.request<{ rows: Report[] }>("/report?" + query, undefined, signal);
          return { date, rows };
        }));
        days.push(...pair);
      }
      return days;
    }
    load().then((days) => {
      if (!signal.aborted) setResult({ sales, days });
    }).catch(() => {
      if (!signal.aborted) setResult({ sales });
    });
    return () => controller.abort();
  }, [client, branch, sales, result]);
  return result?.sales === sales ? result : undefined;
}

function topProducts(sales: Sale[]) {
  const units = new Map<string, { id: string; name: string; count: number }>();
  for (const sale of sales) {
    if (sale.returned_gross >= sale.total + sale.discount) continue;
    const returned = JSON.parse(sale.returned_qty || "{}");
    for (const { id, name, qty } of JSON.parse(sale.lines)) {
      const count = qty - (returned[id] || 0);
      if (count > 0) units.set(id, { id, name, count: (units.get(id)?.count || 0) + count });
    }
  }
  return [...units.values()].sort((a, b) => b.count - a.count).slice(0, 4);
}

function Trend({ days, currency }: { days: Day[]; currency: string }) {
  const { t, language } = useLanguage();
  const [metric, select] = useState<"net" | "profit">("net");
  const [chosen, choose] = useState("");
  const [index, pick] = useState(6);
  const units = [...new Set([currency, ...days.flatMap((day) => day.rows.map((row) => row.currency))])];
  const unit = units.includes(chosen) ? chosen : currency;
  const values = days.map(({ rows }) => {
    const row = rows.find((row) => row.currency === unit);
    return row ? row[metric] : 0;
  });
  const high = Math.max(0, ...values.map((n) => n ?? 0));
  const low = Math.min(0, ...values.map((n) => n ?? 0));
  const scale = (value: number) => 100 * value / (high - low || 1) + "%";
  const missing = values.includes(null);
  const total = values.reduce<number>((sum, n) => sum + (n ?? 0), 0);
  const amount = (n: number | null) => n === null ? "—" : formatMoney(n, unit);
  function label(date: string, short = false) {
    const day = new Date(date);
    // Some mobile browsers lack Myanmar locale data for Intl.DateTimeFormat.
    if (language === "my") {
      if (short) return ["တနင်္ဂနွေ", "တနင်္လာ", "အင်္ဂါ", "ဗုဒ္ဓဟူး", "ကြာသပတေး", "သောကြာ", "စနေ"][day.getUTCDay()];
      const month = ["ဇန်နဝါရီ", "ဖေဖော်ဝါရီ", "မတ်", "ဧပြီ", "မေ", "ဇွန်", "ဇူလိုင်", "ဩဂုတ်", "စက်တင်ဘာ", "အောက်တိုဘာ", "နိုဝင်ဘာ", "ဒီဇင်ဘာ"][day.getUTCMonth()];
      return month + " " + day.getUTCDate();
    }
    return day.toLocaleDateString(language, {
      timeZone: "UTC", ...(short ? { weekday: "short" } : { day: "numeric", month: "short" }),
    });
  }
  return (
    <>
      <div className="trend-options">
        <div>
          <button aria-pressed={metric === "net"} onClick={() => select("net")}>{t("Net sales")}</button>
          <button aria-pressed={metric === "profit"} onClick={() => select("profit")}>{t("Estimated profit")}</button>
        </div>
        {units.length > 1 && (
          <select aria-label={t("Currency")} value={unit} onChange={(e) => choose(e.target.value)}>
            {units.map((code) => <option key={code}>{code}</option>)}
          </select>
        )}
      </div>
      <div className="trend-summary" aria-live="polite">
        <div><small>{t("Last 7 days")}</small><strong>{amount(missing ? null : total)}</strong></div>
        <div><small>{label(days[index].date)}</small><b>{amount(values[index])}</b></div>
      </div>
      <div className="week-chart">
        {days.map(({ date }, i) => {
          const value = values[i];
          return (
            <button key={date} aria-pressed={i === index} onClick={() => pick(i)}
              aria-label={label(date) + " · " + amount(value)} title={label(date) + " · " + amount(value)}>
              <span className="plot">
                <span className="axis" style={{ bottom: scale(-low) }} />
                {value === null ? "—" : <span className="bar" data-loss={value < 0}
                  style={{ height: scale(Math.abs(value)), bottom: scale(Math.min(0, value) - low) }} />}
              </span>
              {language === "my" && <span className="day-number">{new Date(date).getUTCDate()}</span>}
              <span className="day-label">{label(date, true)}</span>
            </button>
          );
        })}
      </div>
      {missing && <small>{t("No estimate for days with missing costs.")}</small>}
    </>
  );
}

export function OwnerInsights<P extends Product>({ result, products, sales, currency, photoUrl }: {
  result?: Result;
  products: P[];
  sales: Sale[];
  currency: string;
  photoUrl: (product: P) => string | undefined;
}) {
  const { t } = useLanguage();
  const top = useMemo(() => topProducts(sales), [sales]);
  return (
    <section className="insights">
      <div className="sheet trend">
        {!result ? <p>{t("Loading sales…")}</p> : result.days
          ? <Trend days={result.days} currency={currency} />
          : <p role="alert">{t("Unable to load this report. Refresh and try again.")}</p>}
      </div>
      <div className="sheet best-sellers">
        <h3>{t("Top products")}</h3>
        <small>{t("Units after returns · Latest {count} receipts", { count: sales.length })}</small>
        {!top.length && <p>{t("No items sold after returns.")}</p>}
        {top.map(({ id, name, count }) => {
          const product = products.find((p) => p.id === id);
          const src = product && photoUrl(product);
          return (
            <div key={id} className="ranked">
              <ProductPhoto compact key={src || id} category={product?.category || ""} src={src} />
              <div>
                <strong>{product?.name || name}</strong>
                <div className="rank-track"><div style={{ width: 100 * count / top[0].count + "%" }} /></div>
              </div>
              <b>{count.toLocaleString("en-US")}</b>
            </div>
          );
        })}
      </div>
    </section>
  );
}
