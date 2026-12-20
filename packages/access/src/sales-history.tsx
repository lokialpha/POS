import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import type { Sale } from "./dashboard";
import { useLanguage } from "./language";
import { SessionError, type session } from "./session";

type Page = { sales: Sale[]; next: string | null };
type Request = { filters: string; anchors: string[] };
const first: Request = { filters: "", anchors: [] };

export function SalesHistory({
  client, branch, recent, renderRows, expired,
}: {
  client: ReturnType<typeof session>;
  branch: string;
  recent: Sale[];
  renderRows: (sales: Sale[]) => ReactNode;
  expired: () => void;
}) {
  const { t } = useLanguage();
  const [query, search] = useState(first);
  const [from, setFrom] = useState("");
  const [result, setResult] = useState<{ query: Request; recent: Sale[]; page: Page | null }>();
  const current = result?.query === query && result.recent === recent ? result : null;

  useEffect(() => {
    const controller = new AbortController();
    const params = new URLSearchParams(query.filters);
    params.set("branch", branch);
    const anchor = query.anchors.at(-1);
    if (anchor) params.set("before", anchor);
    client.request<Page>("/sales?" + params, undefined, controller.signal)
      .then((page) => {
        if (!controller.signal.aborted) setResult({ query, recent, page });
      })
      .catch((error) => {
        if (controller.signal.aborted) return;
        if (error instanceof SessionError && error.status === 401) expired();
        else setResult({ query, recent, page: null });
      });
    return () => controller.abort();
  }, [client, branch, query, recent, expired]);

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const params = new URLSearchParams();
    new FormData(event.currentTarget).forEach((value, key) => {
      if (String(value).trim()) params.set(key, String(value).trim());
    });
    search({ filters: params.toString(), anchors: [] });
  }

  const next = current?.page?.next;
  return (
    <section className="sheet sales-history" aria-busy={!current}>
      <h3>{t("Sales history")}</h3>
      <form className="receipt-filters" onSubmit={submit} onReset={() => {
        setFrom("");
        search({ ...first });
      }}>
        <label>
          {t("Find a receipt")}
          <input name="q" type="search" maxLength={100} placeholder={t("Receipt #, customer or payment reference")} />
        </label>
        <label>
          {t("From (Bangkok)")}
          <input name="from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label>
          {t("Through (Bangkok)")}
          <input name="to" type="date" min={from || undefined} />
        </label>
        <button className="action" type="submit">{t("Search")}</button>
        <button type="reset">{t("Reset")}</button>
      </form>
      {!current ? (
        <p role="status">{t("Please wait…")}</p>
      ) : current.page ? (
        <>
          {current.page.sales.length ? renderRows(current.page.sales) : <p role="status">{t("No matching receipts.")}</p>}
          <div className="receipt-pager">
            <button disabled={!query.anchors.length} onClick={() => search({ ...query, anchors: query.anchors.slice(0, -1) })}>
              {t("Previous")}
            </button>
            <span aria-live="polite">{t("Page {number}", { number: query.anchors.length + 1 })}</span>
            <button disabled={!next} onClick={() => next && search({ ...query, anchors: [...query.anchors, next] })}>
              {t("Next")}
            </button>
          </div>
        </>
      ) : (
        <>
          <p role="alert">{t("Unable to load sales history. Search again when connected.")}</p>
          {!query.filters && !query.anchors.length && (
            <>
              <h3>{t("Recent sales")}</h3>
              {renderRows(recent)}
            </>
          )}
        </>
      )}
    </section>
  );
}
