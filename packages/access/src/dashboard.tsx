import { BasketIllustration, CheckoutPanel, HeldList, QuickCash, useHeldSales } from "./register-tools";
import { OwnerInsights, useWeek } from "./owner-insights";
import { Shifts, StockTools, type OperationsData } from "./branch-operations";
import { SalesHistory } from "./sales-history";
import { clearDraft, trackDraft, useDraftGuard } from "./drafts";
import { Closing } from "./closing";
import { PhotoEditor, ProductPhoto, useFavorites } from "./product-display";
import { useLanguage, LanguageSelect } from "./language";
import { ReceiptActions } from "./receipt-actions";
import { useState, useEffect, useRef, type FormEvent } from "react";
import { Lotus, Mark, Riverside } from "./ornaments";
import { session, SessionError, type Workspace } from "./session";

import { Account, Settings, Logo, amount, decimal, formatMoney, type Profile } from "./business";
type Product = {
  id: string;
  name: string;
  category: string;
  barcode: string;
  price: number;
  stock: number;
  revision: number;
  photo_version?: string | null;
};
type Line = Product & { qty: number };
import {
  offlineLimit,
  queuedTotal,
  readQueue,
  reservedStock,
  writeQueue,
  type QueuedSale,
} from "./offline-sales";
import { ReturnItems } from "./returns";
import { Labels } from "./labels";
const promotionDiscount = (gross: number, percent: number) =>
  Number((BigInt(gross) * BigInt(percent) + BigInt(50)) / BigInt(100));
const methods = { cash: "Cash", qr: "QR", bank: "Bank transfer" };
type Method = keyof typeof methods;
export type Sale = {
  payment_method: Method;
  payment_ref: string | null;
  transferred: number;
  customer_name: string | null;
  discount: number;
  promo: string | null;
  refunded: number | null;
  returned_gross: number;
  returned_qty: string | null;
  currency: string;
  profile_id: string | null;
  profile?: Profile;
  id: string;
  lines: string;
  total: number;
  cash: number;
  created_at: string;
};
type Pending = {
  payment_method?: Method;
  payment_ref?: string;
  transferred?: number;
  verified?: boolean;
  customer?: string;
  credit?: boolean;
  promotion?: string;
  displayDiscount?: number;
  currency?: string;
  request_id: string;
  branch: string;
  cash: number;
  items: { id: string; qty: number; price: number }[];
};
import { Suppliers, Purchases, type BuyingData } from "./purchasing";
import { Accounts, type AccountsData } from "./accounts";
const accountTabs = ["Customers", "Balances", "Promotions", "Profit"];
type Records = OperationsData & BuyingData &
  AccountsData & {
    events: {
      id: string;
      product_name: string;
      previous: number | null;
      remaining: number;
      actor: string;
      reason: string;
      recorded_at: string;
    }[];
    products: Product[];
    sales: Sale[];
    staff: { id: string; name: string; role: string; status: string }[];
    profile: Profile | null;
    profiles: Record<string, Profile>;
    today: {
      orders: number;
      totals: {
        currency: string;
        revenue: number;
        cash: number;
        qr: number;
        bank: number;
        credit: number;
      }[];
    };
  };
type Props = {
  client: ReturnType<typeof session>;
  workspace: Workspace;
  platform: boolean;
  expired: () => void;
  reload: () => Promise<void>;
  logout: () => void;
  error: string;
};

const date = (s: string) =>
  new Date(s).toLocaleString("en-GB", {
    timeZone: "Asia/Bangkok",
    dateStyle: "medium",
    timeStyle: "short",
  });
const blank: Product = { id: "", name: "", category: "", barcode: "", price: 0, stock: 0, revision: 0 };

export function Dashboard(props: Props) {
  const { t } = useLanguage();
  const { workspace: w, platform: admin } = props;
  const [password, showPassword] = useState(false);
  const [selected, choose] = useState("");
  const branches = w.rows.filter(
    (b) =>
      b.status === "active" &&
      (!admin || w.shops?.some((t) => t.id === b.tenant_id && t.status === "active")),
  );
  const branch = branches.find((b) => b.id === selected) || branches[0];
  const label = (id?: string) => w.store || w.shops?.find((t) => t.id === id)?.name;
  const [locked, lock] = useState(false);
  const [dirty, markDirty] = useState(false);
  const { root, canLeave } = useDraftGuard(dirty);
  return (
    <main
      ref={root}
      className={"desk " + (admin ? "admin" : "cashier")}
      data-role={w.role}
      onResetCapture={(event) => {
        if (event.target instanceof HTMLFormElement) clearDraft(event.target);
      }}
    >
      <header className="mast">
        <strong>
          <Lotus /> Ace POS
        </strong>
        <span>
          {admin
            ? t("Console")
            : w.role === "owner"
              ? t("Business owner")
              : t(w.role.charAt(0).toUpperCase() + w.role.slice(1))}
        </span>
        {branch && (
          <select
            aria-label={t("Store and branch")}
            disabled={locked}
            value={branch.id}
            onChange={(e) => {
              if (canLeave("Leave this branch and discard the open cart?")) {
                markDirty(false);
                choose(e.target.value);
              }
            }}
          >
            {branches.map((b) => (
              <option key={b.id} value={b.id}>
                {label(b.tenant_id)} · {b.name}
              </option>
            ))}
          </select>
        )}
        <small className="operator"><Mark name="Staff" />{w.name}</small>
        <LanguageSelect />
        <button disabled={locked || dirty} onClick={() => showPassword(true)}>
          {t("Password")}
        </button>
        <button disabled={locked} onClick={() => {
          if (canLeave("Sign out and discard the open cart?")) props.logout();
        }}>
          {t("Sign out")}
        </button>
      </header>
      {password && <Account client={props.client} close={() => showPassword(false)} />}
      {props.error && <p role="alert">{t(props.error)}</p>}
      {branch ? (
        <Desk
          key={[branch.id, w.userId, w.role].join(":")}
          {...props}
          branch={branch.id}
          store={label(branch.tenant_id) + " · " + branch.name}
          lock={lock}
          markDirty={markDirty}
          canLeave={canLeave}
        />
      ) : (
        <section>
          {t("No active branches are assigned.")} <button onClick={props.reload}>{t("Refresh")}</button>
        </section>
      )}
    </main>
  );
}

function Desk({
  client,
  platform,
  workspace,
  branch,
  store,
  reload,
  expired,
  lock,
  markDirty,
  canLeave,
}: Props & {
  canLeave: () => boolean;
  markDirty: (value: boolean) => void;
  branch: string;
  store: string;
  lock: (value: boolean) => void;
}) {
  const { t } = useLanguage();
  const warehouse = workspace.role === "warehouse";
  const owner = workspace.role === "owner";
  const buying = owner || workspace.role === "manager";
  const admin = platform || owner || warehouse || workspace.role === "manager";
  const [tab, navigate] = useState(warehouse ? "Inventory" : admin ? "Overview" : "Register");
  const [navOpen, setNavOpen] = useState(false);
  const [records, set] = useState<Records>();
  const weekly = useWeek(client, branch, buying && tab === "Overview" ? records?.sales : undefined);
  const [staffForm, showStaff] = useState<"create" | { id: string; name: string }>();
  const [saved, setSaved] = useState(false);
  const currency = records?.profile?.currency || "MMK";
  const money = (value: number, unit = currency) => formatMoney(value, unit);
  const revenue = records?.today.totals.map((t) => money(t.revenue, t.currency)).join(" · ") || money(0);
  const step = currency === "MMK" ? 1 : 0.01;
  const [query, search] = useState("");
  const [folder, chooseFolder] = useState<{ category: string } | "all" | null>(null);
  const [pinnedOnly, setPinnedOnly] = useState(false);
  const folderHeading = useRef<HTMLHeadingElement>(null);
  const focusFolder = useRef(false);
  const folderPicker = useRef<HTMLDialogElement>(null);
  const [pickerOpen, setPickerOpen] = useState(false);
  const categoryStrip = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!query && categoryStrip.current) {
      const strip = categoryStrip.current;
      const active = strip.querySelector<HTMLElement>('[aria-pressed="true"]');
      if (active && strip.scrollWidth > strip.clientWidth) {
        const left = active.getBoundingClientRect().left - strip.getBoundingClientRect().left;
        if (left < 0 || left + active.offsetWidth > strip.clientWidth) {
          strip.scrollLeft += left - (strip.clientWidth - active.offsetWidth) / 2;
        }
      }
    }
    if (focusFolder.current) {
      focusFolder.current = false;
      folderHeading.current?.focus();
    }
  }, [folder, query, pinnedOnly]);
  function showFolder(next: typeof folder) {
    folderPicker.current?.close();
    setPageSize(48);
    setPinnedOnly(false);
    focusFolder.current = admin;
    search("");
    chooseFolder(next);
  }
  const [pageSize, setPageSize] = useState(48);
  const [showHeld, setShowHeld] = useState(false);
  const [cart, update] = useState<Line[]>([]);
  useEffect(() => {
    markDirty(cart.length > 0);
  }, [cart, markDirty]);
  const [customer, chooseCustomer] = useState("");
  const [promotion, choosePromo] = useState("");
  const [method, setMethod] = useState<Method>("cash");
  const [reference, setReference] = useState("");
  const [verified, verify] = useState(false);
  const digital = method !== "cash";
  function switchMethod(next: Method) {
    setMethod(next);
    setReference("");
    verify(false);
    tender("");
    allowCredit(false);
  }
  const [credit, allowCredit] = useState(false);
  const current = records?.customers?.find((c) => c.active && c.id === customer);
  const promo = records?.promotions?.find((p) => p.active && p.id === promotion);
  function resetOptions() {
    switchMethod("cash");
    chooseCustomer("");
    choosePromo("");
    allowCredit(false);
  }
  const [cash, tender] = useState("");
  const [busy, wait] = useState(false);
  const [message, warn] = useState("");
  const [edit, open] = useState<Product>();
  const [preparingPhoto, setPreparingPhoto] = useState(false);
  const favorites = useFavorites("ace.favorites.v1:" + workspace.userId + ":" + branch);
  function photoUrl(product: Product) {
    return product.photo_version ? client.photoUrl(branch, product.id, product.photo_version) : undefined;
  }
  const [sale, receipt] = useState<Sale>();
  const lookupInput = useRef<HTMLInputElement>(null);
  const scanned = useRef(false);
  const receiptProfile =
    sale?.profile || (sale?.profile_id ? records?.profiles[sale.profile_id] : undefined);
  const paid = (n: number) => money(n, sale?.currency || "MMK");
  const received = amount(cash || "0", currency);
  const pendingKey = "ace.checkout.v1:" + workspace.userId + ":" + branch;
  const queueKey = pendingKey + ":offline";
  const held = useHeldSales("ace.held.v1:" + workspace.userId + ":" + branch);
  // The queue is shared by all tabs for this register. A sale can leave it
  // before this tab receives updated stock, including on a partial sync.
  const stockKey = queueKey + ":stock-version";
  const stockVersion = useRef<string | null>(null);
  const [stockOutdated, setStockOutdated] = useState(false);
  const [offline, setOffline] = useState(false);
  const [queue, setQueue] = useState<QueuedSale[]>([]);
  const [blocked, setBlocked] = useState("");
  const [queueAvailable, setQueueAvailable] = useState(false);
  const [pending, remember] = useState<Pending | null>(null);
  const [ready, readyForSales] = useState(false);
  const endpoint = "/register?branch=" + branch;

  useEffect(() => {
    const controller = new AbortController();
    let version: string | null = null;
    try {
      if (!admin) version = localStorage.getItem(stockKey);
    } catch {
      // The existing register check below will block sales if storage is unavailable.
    }
    client
      .request<Records>(endpoint, undefined, controller.signal)
      .then(async (data) => {
        if (controller.signal.aborted) return;
        set(data);
        if (admin) return;
        stockVersion.current = version;
        setStockOutdated(version !== localStorage.getItem(stockKey));
        const stored = localStorage.getItem(pendingKey);
        if (stored) {
          const last: Pending = JSON.parse(stored);
          remember(last);
          const result = await client.request<{ sale: Sale | null }>(
            "/sales/lookup?branch=" + branch + "&request_id=" + encodeURIComponent(last.request_id),
            undefined,
            controller.signal,
          );
          if (controller.signal.aborted) return;
          if (result.sale) {
            if (localStorage.getItem(pendingKey) === stored) localStorage.removeItem(pendingKey);
            remember(null);
            receipt(result.sale);
          }
        }
        readyForSales(true);
      })
      .catch((e) => {
        if (!controller.signal.aborted) {
          if (e.status === 401) expired();
          else
            warn(
              "Unable to verify the register. Check browser storage and connection, then reload this page.",
            );
        }
      });
    return () => controller.abort();
  }, [client, endpoint, expired, admin, branch, pendingKey, stockKey]);

  useEffect(() => {
    if (admin) return;
    function loadQueue() {
      try {
        setQueue(readQueue(queueKey));
        setStockOutdated(stockVersion.current !== localStorage.getItem(stockKey));
        setQueueAvailable(true);
      } catch {
        setQueueAvailable(false);
        warn("Offline sales storage is unavailable. Keep this tab open and check browser storage.");
      }
    }
    function storageChanged(event: StorageEvent) {
      if (event.key === queueKey || event.key === stockKey || event.key === null) loadQueue();
    }
    loadQueue();
    window.addEventListener("storage", storageChanged);
    return () => window.removeEventListener("storage", storageChanged);
  }, [admin, queueKey, stockKey]);

  function invalidateStock() {
    setStockOutdated(true);
    localStorage.setItem(stockKey, crypto.randomUUID());
  }

  async function perform(task: () => Promise<void>) {
    if (busy) return;
    wait(true);
    lock(true);
    warn("");
    try {
      await task();
    } catch (e) {
      if (e instanceof SessionError && e.status === 401) expired();
      else
        warn(
          e instanceof SessionError ? e.message : "Connection interrupted. Refresh sales before retrying.",
        );
    } finally {
      wait(false);
      lock(false);
    }
  }
  async function refresh(signal?: AbortSignal) {
    const version = admin ? null : localStorage.getItem(stockKey);
    const data = await client.request<Records>(endpoint, undefined, signal);
    if (!admin) {
      stockVersion.current = version;
      setStockOutdated(version !== localStorage.getItem(stockKey));
    }
    if (
      data.profile?.currency !== records?.profile?.currency &&
      (data.profile?.currency || "MMK") !== currency &&
      cart.length
    ) {
      update([]);
      resetOptions();
      tender("");
      warn("Currency changed. Select products again.");
    }
    verify(false);
    set(data);
    return data;
  }
  function go(next: string) {
    if (tab !== next && !canLeave()) return;
    setSaved(false);
    navigate(next);
    setNavOpen(false);
    search("");
    chooseFolder(null);
    setPinnedOnly(false);
    setPageSize(48);
    warn("");
  }
  function change(p: Product, delta: number) {
    verify(false);
    const item = cart.find((x) => x.id === p.id);
    const qty = (item?.qty || 0) + delta;
    if (qty === 0 && cart.length === 1) resetOptions();
    if (delta > 0 && (qty > p.stock || qty > 9999 || (!item && cart.length >= 100)))
      return warn("Quantity exceeds availability or register limit.");

    warn("");
    tender("");
    update(
      !item
        ? [...cart, { ...p, qty }]
        : qty === 0
          ? cart.filter((x) => x !== item)
          : cart.map((x) => (x === item ? { ...x, qty } : x)),
    );
  }
  const subtotal = cart.reduce((n, p) => n + p.qty * p.price, 0);
  const discount = promotionDiscount(subtotal, promo?.percent || 0);
  const total = subtotal - discount;
  const reserved = reservedStock(queue);
  const products = (records?.products || []).map((product) => ({
    ...product,
    stock: Math.max(0, product.stock - (reserved.get(product.id) ?? 0)),
  }));
  const stale =
    (!!customer && !current) ||
    (!!promotion && !promo) ||
    cart.some((item) => {
      const now = products.find((p) => p.id === item.id);
      return !now || now.price !== item.price || now.stock < item.qty;
    });
  const favoriteProducts = favorites.ids.flatMap((id) => products.filter((p) => p.id === id));
  const low = products.filter((p) => p.stock <= 5);
  const groups = new Map<string, number>();
  for (const product of products) groups.set(product.category, (groups.get(product.category) ?? 0) + 1);
  const folders = Array.from(groups).sort(([a], [b]) => a.localeCompare(b));
  const term = query.trim().toLocaleLowerCase();
  const activeCategory = typeof folder === "object" && folder !== null ? folder.category : null;
  const categoryName = (name: string) => name || t("Uncategorized");
  const showingProducts = folder !== null || Boolean(term);
  const visible = term
    ? products.filter((p) =>
        [p.name, p.barcode, p.category].some((value) => value.toLocaleLowerCase().includes(term)),
      )
    : activeCategory === null
      ? products
      : products.filter((p) => p.category === activeCategory);
  const shown = term || activeCategory !== null ? visible : pinnedOnly ? favoriteProducts : products;
  const itemCount = cart.reduce((sum, line) => sum + line.qty, 0);
  const canHold = ready && !admin && !offline && !pending && !queue.length && !stockOutdated;
  const holdError = "Held sales could not be updated. Check browser storage and retry.";
  const referenceWarning = "Clear the payment reference before holding this sale.";
  function editHeld(action: "hold" | "resume" | "discard", id?: string) {
    if (!canHold || busy || (action === "resume" && cart.length)) return;
    if (!navigator.locks || !held.rows) return warn(holdError);
    if (action === "hold") {
      if (!cart.length || stale) return;
      if (verified || reference.trim()) return warn(referenceWarning);
      if (cash && !confirm(t("Hold this cart and clear the cash entry?"))) return;
    }
    if (action === "discard" && !confirm(t("Discard this held sale?"))) return;
    void perform(async () => {
      await navigator.locks.request(pendingKey, async () => {
        try {
          if (localStorage.getItem(pendingKey) || readQueue(queueKey).length ||
              localStorage.getItem(stockKey) !== stockVersion.current) {
            warn("Register changed. Refresh before managing held sales.");
            return;
          }
          const rows = held.read();
          if (action === "hold") {
            if (rows.length >= 20) return warn("Resume or discard a held sale first. Limit 20.");
            held.write([{
              id: crypto.randomUUID(), time: Date.now(), currency, customer, promotion, discount,
              items: cart.map(({ id, qty, price }) => ({ id, qty, price })),
            }, ...rows]);
            warn("Sale held.");
            update([]);
            resetOptions();
            search("");
            return;
          }
          const draft = rows.find((row) => row.id === id);
          if (!draft) return warn("This held sale was already handled in another tab.");
          const remaining = rows.filter((row) => row !== draft);
          if (action === "discard") {
            held.write(remaining);
            if (!remaining.length) setShowHeld(false);
            return;
          }

          // A held cart is unpaid. Resolve it against live catalog data inside the lock.
          const latest = await refresh(AbortSignal.timeout(15000));
          const gross = draft.items.reduce((sum, line) => sum + line.qty * line.price, 0);
          if ((latest.profile?.currency || "MMK") !== draft.currency ||
              (draft.customer && !latest.customers?.some((c) => c.active && c.id === draft.customer)) ||
              (draft.promotion && !latest.promotions?.some((p) => p.active && p.id === draft.promotion &&
                promotionDiscount(gross, p.percent) === draft.discount))) {
            warn("Currency, customer or promotion changed. The held sale was kept.");
            return;
          }
          const lines: Line[] = [];
          for (const item of draft.items) {
            const product = latest.products.find((p) => p.id === item.id);
            if (!product || product.stock < item.qty || product.price !== item.price) {
              warn("Stock or prices changed. The held sale was kept.");
              return;
            }
            lines.push({ ...product, qty: item.qty });
          }
          held.write(remaining);
          resetOptions();
          chooseCustomer(draft.customer);
          choosePromo(draft.promotion);
          update(lines);
          setShowHeld(false);
          search("");
        } catch (error) {
          if (error instanceof SessionError) throw error;
          warn(action === "resume" ? "Could not resume. Check your connection and browser storage." : holdError);
        }
      });
    });
  }

  function scan(e: FormEvent) {
    e.preventDefault();
    if (stockOutdated) return;
    const match = products.find((p) => p.barcode === query.trim().toUpperCase());
    if (!match) return warn(t("No matching barcode."));
    scanned.current = true;
    change(match, 1);
    search("");
  }
  function startOffline() {
    if (!ready || !queueAvailable || !navigator.locks || pending) return;
    resetOptions();
    setOffline(true);
    warn("");
  }

  function queueCashSale() {
    if (
      !offline ||
      !queueAvailable ||
      stockOutdated ||
      !navigator.locks ||
      !records ||
      stale ||
      total < 1 ||
      digital ||
      customer ||
      promotion ||
      credit ||
      !Number.isSafeInteger(received) ||
      received < total ||
      received > 99999999999999
    )
      return;

    const entry: QueuedSale = {
      savedAt: new Date().toISOString(),
      payload: {
        branch,
        request_id: crypto.randomUUID(),
        currency,
        cash: received,
        items: cart.map(({ id, qty, price }) => ({ id, qty, price })),
      },
    };
    void perform(async () => {
      await navigator.locks.request(pendingKey, async () => {
        if (localStorage.getItem(pendingKey)) {
          warn("Resolve the pending online checkout before saving offline sales.");
          return;
        }
        // Recheck inside the same Web Lock as sync, even before a storage event arrives.
        if (stockOutdated || localStorage.getItem(stockKey) !== stockVersion.current) {
          setStockOutdated(true);
          return;
        }
        const current = readQueue(queueKey);
        const stock = reservedStock(current);
        const fits = entry.payload.items.every((item) => {
          const product = records.products.find((row) => row.id === item.id);
          return product && product.stock - (stock.get(item.id) ?? 0) >= item.qty;
        });
        if (!fits || current.length >= offlineLimit) {
          setQueue(current);
          warn("The offline stock or queue limit was reached. Sync sales before continuing.");
          return;
        }
        const next = [...current, entry];
        writeQueue(queueKey, next);
        setQueue(next);
        update([]);
        tender("");
        search("");
        warn("Cash sale saved on this device.");
      });
    });
  }

  function lookupOffline(id: string) {
    return client.request<{ sale: Sale | null }>(
      "/sales/lookup?branch=" + branch + "&request_id=" + encodeURIComponent(id),
      undefined,
      AbortSignal.timeout(15000),
    );
  }

  function syncOffline() {
    if (!queueAvailable || !navigator.locks || pending || cart.length) return;
    void perform(async () => {
      await navigator.locks.request(pendingKey, async () => {
        if (localStorage.getItem(pendingKey)) {
          warn("Resolve the pending online checkout before saving offline sales.");
          return;
        }
        let current = readQueue(queueKey);
        setBlocked("");
        while (current.length) {
          const id = current[0].payload.request_id;
          try {
            await client.request("/sales", current[0].payload, AbortSignal.timeout(15000));
          } catch (error) {
            if (error instanceof SessionError && [409, 422].includes(error.status)) {
              // A stable request ID lets us distinguish rejection from a lost successful response.
              const result = await lookupOffline(id);
              if (!result.sale) {
                setBlocked(id);
                warn("A queued sale needs review. Check stock, prices and cash received.");
                return;
              }
            } else {
              throw error;
            }
          }
          // Publish the invalidation before releasing this sale's stock reservation.
          invalidateStock();
          current = current.slice(1);
          writeQueue(queueKey, current);
          setQueue(current);
        }
        await refresh();
        setOffline(false);
        warn("Offline sales synced.");
      });
    });
  }

  function resolveRefund(id: string) {
    if (
      blocked !== id ||
      !navigator.locks ||
      !confirm(t("I have refunded the customer in full. Remove this unsynced sale?"))
    )
      return;
    void perform(async () => {
      await navigator.locks.request(pendingKey, async () => {
        const current = readQueue(queueKey);
        if (current[0]?.payload.request_id !== id) {
          setQueue(current);
          setBlocked("");
          warn("Queue changed. Check sales history before taking any further action.");
          return;
        }
        const result = await lookupOffline(id);
        if (result.sale) {
          warn("This sale is already recorded. Handle the refund in Sales and sync the queue.");
          return;
        }
        const historyKey = queueKey + ":refunds";
        const history = readQueue(historyKey).filter((entry) => entry.payload.request_id !== id);
        writeQueue(
          historyKey,
          [{ ...current[0], refundedAt: new Date().toISOString() }, ...history].slice(0, offlineLimit),
        );
        writeQueue(queueKey, current.slice(1));
        setQueue(current.slice(1));
        setBlocked("");
      });
    });
  }

  function charge() {
    if (offline && !pending) {
      queueCashSale();
      return;
    }
    if (
      !pending &&
      !digital &&
      received < total &&
      (!credit ||
        !current ||
        !confirm(
          t("Charge {amount} to {customer}?", {
            amount: money(total - received),
            customer: current.name + " · " + current.phone,
          }),
        ))
    )
      return;
    const payload: Pending = pending ?? {
      branch,
      request_id: crypto.randomUUID(),
      currency,
      cash: digital ? 0 : received,
      ...(digital
        ? { payment_method: method, payment_ref: reference.trim(), transferred: total, verified }
        : {}),
      ...(current ? { customer, credit } : {}),
      ...(promo ? { promotion, displayDiscount: discount } : {}),
      items: cart.map(({ id, qty, price }) => ({ id, qty, price })),
    };
    void perform(async () => {
      if (!navigator.locks) {
        warn("Use a browser with Web Locks for safe checkout.");
        return;
      }
      await navigator.locks.request(pendingKey, async () => {
        const stored = localStorage.getItem(pendingKey);
        if (!pending && readQueue(queueKey).length) {
          warn("Sync the offline sales before completing an online sale.");
          return;
        }
        const encoded = JSON.stringify(payload);
        if (stored && stored !== encoded) {
          warn("A checkout is pending in another tab. Reload this page.");
          return;
        }
        if (!stored && pending) {
          warn("Checkout was resolved elsewhere. Reload this page.");
          return;
        }
        localStorage.setItem(pendingKey, encoded);
        remember(payload);
        try {
          await client.request("/sales", payload);
        } catch (e) {
          if (e instanceof SessionError && [409, 422].includes(e.status)) {
            localStorage.removeItem(pendingKey);
            remember(null);
            if (payload.payment_method && payload.payment_method !== "cash") {
              verify(false);
              warn(
                "Payment not recorded by this request. Check Sales for an existing transfer and verify stock, reference and amount before retrying. Do not collect twice.",
              );
              return;
            }
          }
          throw e;
        }
        const result = await client.request<{ sale: Sale | null }>(
          "/sales/lookup?branch=" + branch + "&request_id=" + payload.request_id,
        );
        if (!result.sale) throw new Error("Missing receipt");
        invalidateStock();
        localStorage.removeItem(pendingKey);
        remember(null);
        receipt(result.sale);
        update([]);
        resetOptions();
        tender("");
        search("");
        await refresh();
      });
    });
  }
  function save(e: FormEvent<HTMLFormElement>) {
    const form = e.currentTarget;
    e.preventDefault();
    if (preparingPhoto) return;
    const inputs = Object.fromEntries(new FormData(e.currentTarget));
    void perform(async () => {
      await client.request("/products", {
        branch,
        ...inputs,
        currency,
        price: amount(String(inputs.price), currency),
        ...(edit?.id ? { id: edit.id, revision: edit.revision } : {}),
      });
      clearDraft(form);
      open(undefined);
      go(warehouse ? "Inventory" : "Products");
      await refresh();
    });
  }
  function manage(fields: Record<string, string>, form?: HTMLFormElement) {
    void perform(async () => {
      await client.request("/manage", { branch, ...fields });
      if (form) {
        clearDraft(form);
        if (fields.new_code) form.reset();
      }
      await refresh();
      await reload();
    });
  }
  const saleRows = (sales: Sale[]) =>
    sales.map((s) => (
        <button className="row" key={s.id} onClick={() => receipt(s)}>
          <span>
            #{s.id.slice(-8).toUpperCase()}
            <small>
              {date(s.created_at)} · {s.customer_name || t("Walk-in")}{" "}
              {fullyReturned(s)
                ? " · " + t("RETURNED")
                : s.refunded != null
                  ? " · " + t("PARTIAL RETURN")
                  : s.cash + s.transferred < s.total
                    ? " · " + t("CREDIT SALE")
                    : " · " + t(methods[s.payment_method])}{" "}
              {s.payment_ref}
            </small>
          </span>
          <strong>{money(s.total, s.currency)} ›</strong>
        </button>
    ));
  const catalog = (list: Product[]) => (
    <div className="sheet">
      {!list.length && <p>{t("No products to display.")}</p>}
      {list.map((p) => (
        <button key={p.id} className="row" onClick={() => open(p)}>
          <span>
            {p.photo_version && (
              <ProductPhoto key={p.photo_version} src={photoUrl(p)} category={p.category} compact />
            )}
            {p.name}
            <small>
              {p.category} · {p.barcode}
            </small>
          </span>
          <span>{money(p.price)}</span>
          <strong className={p.stock <= 5 ? "low" : ""}>
            {p.stock} {t("in stock ›")}
          </strong>
        </button>
      ))}
    </div>
  );
  function savePurchase(
    path: string,
    body: Record<string, unknown>,
    complete: (duplicate: boolean) => void,
  ) {
    void perform(async () => {
      try {
        const result = await client.request<{ duplicate?: boolean }>(path, { branch, ...body });
        complete(Boolean(result.duplicate));
      } catch (error) {
        if (error instanceof SessionError && error.status === 401) throw error;
        if (error instanceof SessionError && [409, 422].includes(error.status)) {
          if (path === "/shifts") return warn("Check the shift, order count and cash difference. Refresh and review before retrying.");
          if (path === "/transfers") return warn("Check destination barcode, stock, cost and currency. Refresh before retrying.");
          if (path === "/opening-costs" || path === "/purchase-returns")
            return warn("Stock, cost or balance changed. Refresh and review before retrying.");
          warn(
            path === "/suppliers"
              ? "Check the supplier name for duplicates or refresh and reopen the supplier."
              : "Check the invoice number, currency and stock limits. A recorded invoice cannot be changed.",
          );
        } else
          warn(
            "Could not confirm the save. Refresh and check the records before retrying with the same reference.",
          );
        return;
      }
      await refresh();
    });
  }
  function postAccount(fields: Record<string, unknown>, done: () => void) {
    void perform(async () => {
      try {
        await client.request("/accounts", { branch, ...fields });
      } catch (e) {
        if (e instanceof SessionError && e.status === 401) throw e;
        warn(
          e instanceof SessionError && e.status === 422
            ? "Check the details. Phone numbers and promotion codes must be unique."
            : "Refresh and check the record before retrying. The balance, reference or connection may have changed.",
        );
        return;
      }
      done();
      await refresh();
    });
  }
  const fullyReturned = (row: Sale) => row.returned_gross >= row.total + row.discount;
  const notice = message === "Sale held."
    ? <p className="held-notice" role="status">{t(message)}</p>
    : message && <p role="alert">{t(message)}</p>;
  const lookup = (
    <form className="lookup" onSubmit={admin ? (e) => e.preventDefault() : scan}>
      {!admin && <Mark name="Search" />}
      <input
        ref={lookupInput}
        type="search"
        value={query}
        onChange={(e) => { search(e.target.value); setPageSize(48); }}
        aria-label={t("Search all products")}
        placeholder={t(admin ? "Search all products" : "Search or scan")}
        title={t(admin ? "Search all products" : "Search all products or scan barcode")}
      />
      {!admin && <Mark name="Labels" />}
    </form>
  );
  const browseHeader = (
    <div className="browse-header">
      {showingProducts && (
        <button type="button" className="browse-back" onClick={() => showFolder(null)}>
          <span aria-hidden="true">←</span> {t("Categories")}
        </button>
      )}
      <h2 ref={folderHeading} tabIndex={-1}>
        {term
          ? t("Search results")
          : activeCategory !== null
            ? categoryName(activeCategory)
            : folder === "all"
              ? t("All products")
              : t("Categories")}
      </h2>
      {showingProducts && <small role="status">{t("{count} products", { count: visible.length })}</small>}
    </div>
  );
  const folderGrid = products.length ? (
    <div className="product-folders" aria-label={t("Product categories")}>
      {folders.map(([name, count]) => (
        <button
          type="button"
          key={name}
          onClick={() => showFolder({ category: name })}
          className="product-folder"
        >
          <span className="folder-symbol" aria-hidden="true">
            <Mark name={name} />
          </span>
          <strong>{categoryName(name)}</strong>
          <small>{t("{count} products", { count })}</small>
          <span className="folder-arrow" aria-hidden="true">
            ›
          </span>
        </button>
      ))}
      <button type="button" className="product-folder all-products" onClick={() => showFolder("all")}>
        <span className="folder-symbol" aria-hidden="true">
          <Mark name="Overview" />
        </span>
        <strong>{t("All products")}</strong>
        <small>{t("{count} products", { count: products.length })}</small>
        <span className="folder-arrow" aria-hidden="true">
          ›
        </span>
      </button>
    </div>
  ) : (
    <p className="sheet">{t("No products to display.")}</p>
  );
  function productTiles(list: Product[]) {
    return (
      <div className="tiles photo-tiles">
        {list.map((p) => {
          const starred = favorites.ids.includes(p.id);
          const inCart = cart.find((line) => line.id === p.id)?.qty ?? 0;
          return (
            <div key={p.id} className="product-tile" data-picked={!!inCart} data-many={inCart >= 10} data-low={p.stock <= 5}>
              <button
                className="product-pick"
                type="button"
                disabled={stockOutdated || !p.stock || inCart >= p.stock}
                title={p.name + " · " + p.barcode}
                onClick={() => change(p, 1)}
              >
                <ProductPhoto key={p.photo_version || "empty"} src={photoUrl(p)} category={p.category} />
                <span className="product-tile-body">
                  <strong>{p.name}</strong>
                  <b>{money(p.price)}</b>
                  <small>{stockOutdated ? t("Refresh") : p.stock + " " + t("available")}</small>
                </span>
              </button>
              {!!inCart && <span className="picked-count">{inCart} ×</span>}
              <button
                className="favorite-toggle"
                type="button"
                aria-pressed={starred}
                aria-label={t(starred ? "Remove {name} from favorites" : "Add {name} to favorites", {
                  name: p.name,
                })}
                onClick={() =>
                  warn(
                    favorites.toggle(
                      p.id,
                      products.map((item) => item.id),
                    ),
                  )
                }
              >
                <Mark name="Star" />
              </button>
            </div>
          );
        })}
      </div>
    );
  }
  const menu = !admin
    ? [{ label: "Workspace", items: ["Register", "My sales", ...(records?.shifts ? ["Shifts"] : [])] }]
    : [
        {
          label: "Stockroom",
          items: warehouse
            ? ["Inventory", "Stock history", "Labels"]
            : ["Overview", "Products", "Inventory", ...(buying && records?.values ? ["Stock value"] : []), "Stock history", "Labels"],
        },
        ...(buying
          ? [{ label: "Operations", items: ["Suppliers", "Purchases", "Customers", "Promotions"] }]
          : []),
        ...(!warehouse
          ? [
              {
                label: "Finance",
                items: buying ? ["Sales", "Balances", "Profit", ...(records?.shifts ? ["Shifts"] : []), "Day closing"] : ["Sales"],
              },
            ]
          : []),
        ...(platform || owner
          ? [
              {
                label: "Administration",
                items: owner ? ["Stores", "Staff", "Settings"] : ["Stores", "Staff"],
              },
            ]
          : []),
      ];
  return (
    <fieldset disabled={busy} className="body">
      <div className={admin ? "workspace-layout management-layout" : "workspace-layout register-layout"}>
        <nav className="workspace-nav" aria-label={t("Workspace")}>
          {admin && (
            <button
              type="button"
              className="workspace-menu-toggle"
              aria-expanded={navOpen}
              aria-controls="workspace-links"
              onClick={() => setNavOpen((value) => !value)}
            >
              <Mark name="Overview" /> {t("Menu")} <span aria-hidden="true">{navOpen ? "−" : "+"}</span>
            </button>
          )}
          <div id="workspace-links" className="workspace-groups" data-open={navOpen}>
            {menu.map((group) => (
              <div key={group.label} className="workspace-group" role="group" aria-label={t(group.label)}>
                {admin && <span className="workspace-group-label">{t(group.label)}</span>}
                <div className="workspace-links">
                  {group.items.map((name) => (
                    <button
                      key={name}
                      aria-current={name === tab ? "page" : undefined}
                      data-active-shift={name === "Shifts" && !admin && records?.shifts?.some((s) => !s.closed_at)}
                      onClick={() => go(name)}
                    >
                      <Mark name={name} />
                      {t(name)}
                    </button>
                  ))}
                </div>
              </div>
            ))}
          </div>
          {tab === "Register" && ready && !pending && !offline && !queue.length && (
            <button
              className="held-open"
              aria-label={t("Held sales") + " · " + (held.rows?.length ?? 0)}
              disabled={!canHold || !held.rows?.length}
              onClick={() => { warn(""); setShowHeld(true); }}
            >
              <Mark name="Hold" /> <span>{t("Held sales")}</span> <b>{held.rows?.length ?? 0}</b>
            </button>
          )}
          <button
            className="refresh"
            aria-label={t("↻ Refresh")}
            title={t("Refresh")}
            onClick={() =>
              perform(async () => {
                await refresh();
                await reload();
              })
            }
          >
            <span>{t("↻ Refresh")}</span>
          </button>
        </nav>
        <div className="workspace-content">
          <div className={"title" + (tab === "Register" ? " register-title" : "")}>
            <div>
              <small>{store}</small>
              <h1>{t(tab)}</h1>
            </div>
            {admin && !warehouse && ["Overview", "Products", "Inventory"].includes(tab) && (
              <button
                className="action"
                onClick={() => {
                  warn("");
                  open(activeCategory === null ? blank : { ...blank, category: activeCategory });
                }}
              >
                {t("+ Add product")}
              </button>
            )}
          </div>
          {!edit && notice}
          {tab === "Register" && ready && !held.rows && <p role="alert">{t(holdError)}</p>}
          {!records ? (
            <p>{t("Loading branch…")}</p>
          ) : (
            <>
              {admin && tab === "Labels" && <Labels products={products} currency={currency} />}
              {tab === "Shifts" && records.shifts && (buying || !admin) && (
                <Shifts shifts={records.shifts} currency={currency} save={savePurchase} cashier={!admin}
                  blocked={!!cart.length || !!pending || !!queue.length || offline || stockOutdated || !ready} />
              )}
              {buying && records.values && tab === "Stock value" && (
                <StockTools data={records} products={products} currency={currency} branch={branch}
                  branches={workspace.rows} save={savePurchase} canLeave={canLeave} />
              )}
              {buying && tab === "Day closing" && (
                <Closing
                  client={client}
                  branch={branch}
                  currency={currency}
                  onBusy={(value) => { lock(value); wait(value); }}
                />
              )}
              {buying && accountTabs.includes(tab) && (
                <Accounts
                  key={tab + currency}
                  tab={tab}
                  data={records}
                  store={store}
                  client={client}
                  branch={branch}
                  currency={currency}
                  save={postAccount}
                  canLeave={canLeave}
                />
              )}
              {buying && tab === "Suppliers" && (
                <Suppliers suppliers={records.suppliers} save={savePurchase} canLeave={canLeave} />
              )}
              {buying && tab === "Purchases" && (
                <Purchases
                  key={currency}
                  currency={currency}
                  products={products}
                  suppliers={records.suppliers}
                  purchases={records.purchases}
                  returns={records.supplier_returns}
                  balances={records.payment}
                  save={savePurchase}
                  openSuppliers={() => go("Suppliers")}
                />
              )}
              {tab === "Overview" && (
                <>
                  {buying && (
                    <div className="owner-shortcuts" aria-label={t("Quick actions")}>
                      {["Day closing", "Purchases", "Inventory"].map((name) => (
                        <button key={name} type="button" onClick={() => go(name)}>
                          <Mark name={name} />
                          {t(name)}
                        </button>
                      ))}
                    </div>
                  )}
                  <div className="figures">
                    {[
                      ["Sales today", revenue],
                      ["Orders today", records.today.orders],
                      ["Products", products.length],
                      ["Low stock", low.length],
                    ].map(([k, v]) => (
                      <div className="sheet" key={k}>
                        {k === "Sales today" && <Riverside />}
                        <small>
                          <Mark name={String(k)} />
                          {t(String(k))}
                        </small>
                        <strong>{v}</strong>
                      </div>
                    ))}
                  </div>
                  {buying && (
                    <OwnerInsights result={weekly} sales={records.sales} products={products} currency={currency} photoUrl={photoUrl} />
                  )}
                  <div className="columns">
                    <div className="sheet">
                      <h3>{t("Recent sales")}</h3>
                      {!records.sales.length && <p>{t("No sales recorded yet.")}</p>}
                      {saleRows(records.sales.slice(0, 5))}
                    </div>
                    <div>
                      <h3>{t("Low stock · 5 or fewer")}</h3>
                      {catalog(low.slice(0, 5))}
                    </div>
                  </div>
                </>
              )}
              {["Products", "Inventory"].includes(tab) && (
                <>
                  {lookup}
                  {browseHeader}
                  {showingProducts
                    ? catalog(
                        tab === "Inventory" ? [...visible].sort((a, b) => a.stock - b.stock) : visible,
                      )
                    : folderGrid}
                </>
              )}
              {tab === "Stock history" && (
                <div className="sheet">
                  <h3>{t("Latest 100 stock changes")}</h3>
                  {!records.events.length && <p>{t("No movements yet.")}</p>}
                  {records.events.map((event) => (
                    <div className="row" key={event.id}>
                      <span>
                        {event.product_name}
                        <small>
                          {t(event.reason)} · {event.actor} · {date(event.recorded_at)}
                        </small>
                      </span>
                      <strong>
                        {event.previous ?? "—"} → {event.remaining}
                      </strong>
                    </div>
                  ))}
                </div>
              )}
              {tab === "Stores" && (
                <div className="sheet">
                  <h3>{owner ? workspace.store : t("Store directory")}</h3>
                  {owner &&
                    workspace.rows.map((b) => (
                      <div key={b.id} className="row">
                        {b.name}
                        <small>{b.status}</small>
                      </div>
                    ))}
                  {workspace.shops?.map((shop) => (
                    <div className="row" key={shop.id}>
                      <span>
                        {shop.name}
                        <small>
                          {workspace.rows
                            .filter((b) => b.tenant_id === shop.id)
                            .map((b) => b.name)
                            .join(", ")}
                        </small>
                      </span>
                      {shop.status}
                    </div>
                  ))}
                  <form
                    onChangeCapture={trackDraft}
                    className="lookup"
                    onSubmit={(e) => {
                      e.preventDefault();
                      manage({ name: String(new FormData(e.currentTarget).get("name")) }, e.currentTarget);
                    }}
                  >
                    <input
                      name="name"
                      required
                      maxLength={100}
                      defaultValue={workspace.rows.find((b) => b.id === branch)?.name}
                      aria-label={t("Branch name")}
                    />
                    <button className="action">{t("Rename branch")}</button>
                  </form>
                  {owner && (
                    <form
                      className="new-branch"
                      onChangeCapture={trackDraft}
                      onSubmit={(e) => {
                        e.preventDefault();
                        const form = new FormData(e.currentTarget);
                        manage({ name: String(form.get("name")), new_code: String(form.get("new_code")) }, e.currentTarget);
                      }}
                    >
                      <h3>{t("Add a branch")}</h3>
                      <label>
                        {t("New branch name")}
                        <input name="name" required maxLength={100} />
                      </label>
                      <label>
                        {t("Branch code")}
                        <input name="new_code" required pattern="[A-Za-z0-9_\-]+" maxLength={24} />
                      </label>
                      <button className="action">{t("Add branch")}</button>
                    </form>
                  )}
                </div>
              )}
              {tab === "Settings" && owner && (
                <>
                  {saved && <p role="status">{t("Branch settings saved.")}</p>}
                  <Settings
                    key={records.profile?.id || "original"}
                    profile={records.profile}
                    store={store}
                    products={products}
                    save={(data) =>
                      void perform(async () => {
                        setSaved(false);
                        await client.request("/settings", { branch, ...data });
                        await refresh();
                        setSaved(true);
                      })
                    }
                  />
                </>
              )}
              {staffForm && (
                <Account
                  client={client}
                  branch={staffForm === "create" ? branch : undefined}
                  target={staffForm === "create" ? undefined : staffForm}
                  close={() => showStaff(undefined)}
                  onCreated={() =>
                    perform(async () => {
                      await refresh();
                    })
                  }
                />
              )}
              {tab === "Staff" && (
                <div className="sheet">
                  <h3>{t("Branch access")}</h3>
                  {owner && (
                    <button className="action" onClick={() => showStaff("create")}>
                      {t("Add staff")}
                    </button>
                  )}
                  {!records.staff.length && <p>{t("No branch staff.")}</p>}
                  {records.staff.map((m) => (
                    <div className="row" key={m.id}>
                      <span>
                        {m.name}
                        <small>
                          {t(m.role)} · {t(m.status.charAt(0).toUpperCase() + m.status.slice(1))}
                        </small>
                      </span>
                      {owner && m.status === "active" && (
                        <button onClick={() => showStaff(m)}>{t("Reset password")}</button>
                      )}
                      {m.status !== "invited" && (platform || m.role.toLowerCase() !== "owner") && (
                        <button
                          onClick={() => {
                            if (confirm(t("Change branch access for {name}?", { name: m.name })))
                              manage({
                                membership: m.id,
                                status: m.status === "active" ? "disabled" : "active",
                              });
                          }}
                        >
                          {m.status === "active" ? t("Disable") : t("Enable")}
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              )}
              {tab.includes("ales") && (
                <>
                  <h3>
                    {t("Today")} · {records.today.orders} {t("orders")} · {revenue}
                  </h3>
                  {records.today.totals.map((row) => (
                    <div className="sheet payment-breakdown" key={row.currency}>
                      <b>
                        {t("At checkout ·")} {row.currency}
                      </b>
                      <span>
                        {t("Cash")} {money(row.cash, row.currency)}
                      </span>
                      <span>QR {money(row.qr, row.currency)}</span>
                      <span>
                        {t("Bank")} {money(row.bank, row.currency)}
                      </span>
                      <span>
                        {t("On credit")} {money(row.credit, row.currency)}
                      </span>
                    </div>
                  ))}
                  <SalesHistory
                    client={client}
                    branch={branch}
                    recent={records.sales}
                    renderRows={saleRows}
                    expired={expired}
                  />
                </>
              )}
              {tab === "Register" && ready && !pending && stockOutdated && (
                <p className="sheet" role="alert">
                  {t("Stock changed. Refresh the register before taking another sale.")}
                </p>
              )}
              {tab === "Register" && ready && !pending && (offline || queue.length > 0) && (
                <section className="sheet offline-panel" aria-label={t("Offline sales")}>
                  <div className="row">
                    <span>
                      {t(offline ? "Offline cash mode" : "Offline sales")} · {queue.length}
                    </span>
                    <button disabled={!!cart.length || !queueAvailable} onClick={syncOffline}>
                      {t(queue.length ? "Sync sales" : "Resume online")}
                    </button>
                    {!offline && !!queue.length && (
                      <button disabled={!queueAvailable || stockOutdated} onClick={startOffline}>
                        {t("Work offline")}
                      </button>
                    )}
                  </div>
                  {offline && (
                    <p>{t("Cash only. Keep this register open and sync when the connection returns.")}</p>
                  )}
                  {queue.map((entry) => (
                    <div className="row" key={entry.payload.request_id}>
                      <span>
                        #{entry.payload.request_id.slice(-8)} ·{" "}
                        {money(queuedTotal(entry), entry.payload.currency)}
                        <small>
                          {date(entry.savedAt)} · {t("Waiting to sync")}
                        </small>
                      </span>
                      {blocked === entry.payload.request_id && (
                        <button onClick={() => resolveRefund(entry.payload.request_id)}>
                          {t("Mark cash refunded")}
                        </button>
                      )}
                    </div>
                  ))}
                </section>
              )}
              {tab === "Register" && pending && (
                <div className="sheet" role="status">
                  <h3>{t("Check pending sale")}</h3>
                  <p>
                    {pending.items.length} {t("lines ·")}{" "}
                    {money(
                      pending.items.reduce((sum, l) => sum + l.qty * l.price, 0) -
                        (pending.displayDiscount || 0),
                      pending.currency || "MMK",
                    )}{" "}
                    · {t(methods[pending.payment_method || "cash"])}{" "}
                    {money(pending.transferred ?? pending.cash, pending.currency || "MMK")}{" "}
                    {pending.payment_ref}
                  </p>
                  <p>
                    {t(
                      "Use the original checkout reference to confirm this payment. Do not collect payment twice.",
                    )}
                  </p>
                  <button onClick={() => window.location.reload()}>{t("Check status")}</button>{" "}
                  <button className="action" disabled={!ready} onClick={charge}>
                    {t("Retry same sale")}
                  </button>
                </div>
              )}
              {tab === "Register" && ready && !pending && (offline || !queue.length) && (
                <div className="register">
                  <div className="menu-catalog">
                    <div className="register-tools">
                      {lookup}
                      {!offline && !queue.length && (
                        <button
                          className="offline-shortcut"
                          disabled={!queueAvailable || stockOutdated}
                          onClick={startOffline}
                        >
                          <Mark name="Offline" /> {t("Work offline")}
                        </button>
                      )}
                    </div>
                    <div ref={categoryStrip} className="category-strip" role="group" aria-label={t("Product categories")}>
                      <button
                        className="product-folder"
                        aria-pressed={!term && !pinnedOnly && activeCategory === null}
                        onClick={() => showFolder("all")}
                      >
                        <Mark name="Overview" /> {t("All products")}
                      </button>
                      <button
                        className="product-folder pinned"
                        aria-pressed={!term && pinnedOnly}
                        onClick={() => { showFolder(null); setPinnedOnly(true); }}
                      >
                        <Mark name="Star" /> {t("Favorites")} <span>{favoriteProducts.length}</span>
                      </button>
                      {folders.map(([name]) => (
                        <button
                          className="product-folder"
                          key={name}
                          aria-pressed={!term && activeCategory === name}
                          onClick={() => showFolder({ category: name })}
                        >
                          <Mark name={name} /> {categoryName(name)}
                        </button>
                      ))}
                    </div>
                    <div className="menu-count">
                      <h2>{term ? t("Search results") : pinnedOnly ? t("Favorites") :
                        activeCategory !== null ? categoryName(activeCategory) : t("All products")}</h2>
                      <small role="status">{t("{count} products", { count: shown.length })}</small>
                      {!!folders.length && (
                        <button className="category-picker" aria-haspopup="dialog" onClick={() => {
                          setPickerOpen(true);
                          folderPicker.current?.showModal();
                        }}>
                          <Mark name="Folder" /> {t("Categories")}
                        </button>
                      )}
                    </div>
                    <dialog ref={folderPicker} className="folder-dialog" aria-labelledby="folder-title"
                      onClose={() => setPickerOpen(false)}>
                      <div className="held-title">
                        <h2 id="folder-title">{t("Categories")}</h2>
                        <button onClick={() => folderPicker.current?.close()} aria-label={t("Close")}>×</button>
                      </div>
                      {pickerOpen && folderGrid}
                    </dialog>
                    {!shown.length && (
                      <p className="sheet">
                        {!products.length ? t("No products to display.") :
                          pinnedOnly && !term ? t("Star a product to add it here.") : t("No matching products.")}
                      </p>
                    )}
                    {productTiles(shown.slice(0, pageSize))}
                    {shown.length > pageSize && (
                      <button className="more-products" onClick={() => setPageSize(pageSize + 48)}>
                        {t("Show more products")}
                      </button>
                    )}
                  </div>
                  {showHeld && held.rows && (
                    <HeldList
                      rows={held.rows}
                      name={(id) => products.find((product) => product.id === id)?.name || t("Unavailable")}
                      close={() => { setShowHeld(false); warn(""); }}
                      resume={(id) => editHeld("resume", id)}
                      discard={(id) => editHeld("discard", id)}
                      canResume={!cart.length && canHold}
                      busy={busy}
                      message={message}
                    />
                  )}
                  <CheckoutPanel count={itemCount} total={money(total)}>
                    <div className="basket-heading">
                      <h3><Mark name="Basket" />{t("Current sale")} <span>{itemCount}</span></h3>
                      {canHold && held.rows && (
                        <button className="hold-sale" disabled={!cart.length || stale} onClick={() => editHeld("hold")}>
                          <Mark name="Hold" /> {t("Hold sale")}
                        </button>
                      )}
                    </div>
                    {!cart.length && (
                      <div className="basket-empty">
                        <BasketIllustration />
                        <strong>{t("Your cart is empty")}</strong>
                        <p>{t("Select a product or scan its barcode.")}</p>
                      </div>
                    )}
                    <div className="basket-lines">
                      {cart.map((p) => (
                        <div className="row" key={p.id}>
                          <ProductPhoto src={photoUrl(p)} category={p.category} compact />
                          <span>
                            {p.name}
                            <small>{money(p.price * p.qty)}</small>
                          </span>
                          <div className="step">
                            <button aria-label={t("Remove ") + p.name} onClick={() => change(p, -1)}>
                              −
                            </button>
                            {p.qty}
                            <button aria-label={t("Add ") + p.name} disabled={stockOutdated} onClick={() => change(p, 1)}>
                              +
                            </button>
                          </div>
                        </div>
                      ))}
                    </div>
                    {!offline && cart.length > 0 && (
                      <div className="order-options">
                        <label>
                          {t("Customer")}
                          <select
                            value={customer}
                            onChange={(e) => {
                              verify(false);
                              chooseCustomer(e.target.value);
                              allowCredit(false);
                              tender("");
                            }}
                          >
                            <option value="">{t("Walk-in · pay in full")}</option>
                            {records.customers
                              ?.filter((c) => c.active)
                              .map((c) => (
                                <option value={c.id} key={c.id}>
                                  {c.name} · {c.phone}
                                </option>
                              ))}
                          </select>
                        </label>
                        {current && !digital && (
                          <label className="credit-check">
                            <input
                              type="checkbox"
                              checked={credit}
                              onChange={(e) => allowCredit(e.target.checked)}
                            />{" "}
                            {t("Allow unpaid balance")}
                          </label>
                        )}
                        {!!records.promotions?.some((p) => p.active) && (
                          <label>
                            {t("Promotion")}
                            <select
                              value={promotion}
                              onChange={(e) => {
                                verify(false);
                                choosePromo(e.target.value);
                                tender("");
                              }}
                            >
                              <option value="">{t("No discount")}</option>
                              {records.promotions
                                .filter((p) => p.active)
                                .map((p) => (
                                  <option key={p.id} value={p.id}>
                                    {p.code} · {p.percent}%
                                  </option>
                                ))}
                            </select>
                          </label>
                        )}
                        {promo && (
                          <p>
                            {t("Discount −")}
                            {money(discount)}
                          </p>
                        )}
                      </div>
                    )}
                    {!!cart.length && (
                      <div className="tender-panel">
                        <div className="row checkout-total">
                          <strong>{t("Total")}</strong>
                          <strong>{money(total)}</strong>
                        </div>
                        {!offline && (
                          <div className="pay-methods" role="group" aria-label={t("Payment method")}>
                            {(Object.keys(methods) as Method[]).map((m) => (
                              <button key={m} aria-pressed={m === method} onClick={() => {
                                if (m !== method) {
                                  switchMethod(m);
                                  if (message === referenceWarning) warn("");
                                }
                              }}>
                                <Mark name={m === "cash" ? "Cash" : m === "qr" ? "QR" : "Bank"} />
                                {t(methods[m])}
                              </button>
                            ))}
                          </div>
                        )}
                        {digital ? (
                          <div className="transfer">
                            <small>
                              {t(
                                "Check the incoming payment in your bank or payment app. Ace POS records the transfer manually.",
                              )}
                            </small>
                            <label>
                              {t("Transaction reference")}
                              <input
                                maxLength={80}
                                value={reference}
                                autoComplete="off"
                                placeholder={t("Bank or provider reference")}
                                onChange={(e) => {
                                  setReference(e.target.value);
                                  if (!e.target.value.trim() && message === referenceWarning) warn("");
                                  verify(false);
                                }}
                              />
                            </label>
                            {reference && !/^[A-Za-z0-9._/-]+$/.test(reference.trim()) && (
                              <p role="alert">
                                {t("Use letters, digits, dots, slashes, underscores or hyphens.")}
                              </p>
                            )}
                            <label className="credit-check">
                              <input
                                type="checkbox"
                                checked={verified}
                                onChange={(e) => verify(e.target.checked)}
                              />{" "}
                              {t("I verified receipt of")} {money(total)}
                            </label>
                          </div>
                        ) : (
                          <>
                            <div className="cash-entry">
                              <label>
                                {t("Cash received (")}
                                {currency === "MMK" ? "Ks" : currency})
                                <input
                                  type="number"
                                  min={credit ? 0 : decimal(total, currency)}
                                  inputMode={currency === "MMK" ? "numeric" : "decimal"}
                                  step={step}
                                  value={cash}
                                  placeholder="0"
                                  onChange={(e) => {
                                    tender(e.target.value);
                                  }}
                                />
                              </label>
                              <button
                                className="exact"
                                disabled={!total}
                                onClick={() => {
                                  tender(decimal(total, currency));
                                }}
                              >
                                {t("Exact cash")}
                              </button>
                            </div>
                            <QuickCash currency={currency} received={received} tender={tender} />
                            <div className="cash-summary" aria-live="polite">
                              <span>{received < total ? t("Due ") : t("Change ")}</span>
                              <strong>{Number.isSafeInteger(received) ? money(Math.abs(total - received)) : "—"}</strong>
                              {cash && <button onClick={() => tender("")}>{t("Reset")}</button>}
                            </div>
                          </>
                        )}
                        {stale && (
                          <p role="alert">
                            {t("Stock or prices changed. Clear the cart and select products again.")}
                          </p>
                        )}
                        {message && <p className="mobile-payment-message" role="status">{t(message)}</p>}
                        <div className="charge-actions">
                          <button
                            className="action"
                            disabled={
                              stale ||
                              stockOutdated ||
                              (offline && (!queueAvailable || queue.length >= offlineLimit)) ||
                              !total ||
                              (digital
                                ? !verified || !/^[A-Za-z0-9._/-]+$/.test(reference.trim())
                                : received < 0 || received > 99999999999999 ||
                                  (received < total && (!credit || !current || !cash)) ||
                                  !Number.isSafeInteger(received))
                            }
                            onClick={charge}
                          >
                            {t(offline ? "Save cash sale locally" : "Complete sale")}
                          </button>
                          <button
                            onClick={() => {
                              if (!confirm(t("Clear all items from this sale?"))) return;
                              update([]);
                              resetOptions();
                              tender("");
                              warn("");
                            }}
                          >
                            {t("Clear cart")}
                          </button>
                        </div>
                      </div>
                    )}
                  </CheckoutPanel>
                </div>
              )}
            </>
          )}
        </div>
      </div>
      {edit && (
        <div className="shade">
          <form onChangeCapture={trackDraft} role="dialog" aria-label={t("Product details")} className="sheet popup" onSubmit={save}>
            <h2>{edit.id ? t("Edit product") : t("Add product")}</h2>
            {notice}
            {!warehouse && (
              <PhotoEditor
                key={edit.id || "new"}
                src={photoUrl(edit)}
                category={edit.category}
                onBusy={setPreparingPhoto}
              />
            )}
            {(["name", "category", "barcode", "price", "stock"] as const).map((k) => (
              <label key={k}>
                {k === "price"
                  ? t("Unit price") + " (" + (currency === "MMK" ? "Ks" : currency) + ")"
                  : t(k.charAt(0).toUpperCase() + k.slice(1))}
                <input
                  readOnly={warehouse && k !== "stock"}
                  name={k}
                  list={k === "category" ? "ace-product-categories" : undefined}
                  required
                  defaultValue={
                    k === "price" && edit.price
                      ? decimal(edit.price, currency)
                      : edit[k] || (k === "stock" ? 0 : "")
                  }
                  type={["price", "stock"].includes(k) ? "number" : "text"}
                  step={k === "price" ? step : 1}
                  min={k === "price" ? step : 0}
                />
              </label>
            ))}
            <datalist id="ace-product-categories">
              {folders
                .filter(([name]) => name)
                .map(([name]) => (
                  <option key={name} value={name} />
                ))}
            </datalist>
            {edit.id && (
              <label>
                {t("Stock change reason")}
                <input name="note" maxLength={120} placeholder={t("Stock count, delivery, damage…")} />
              </label>
            )}
            <button
              type="button"
              disabled={preparingPhoto}
              onClick={() => {
                open(undefined);
                warn("");
              }}
            >
              {t("Cancel")}
            </button>{" "}
            <button className="action" disabled={preparingPhoto}>
              {t("Save product")}
            </button>
          </form>
        </div>
      )}
      {sale && (
        <div className="shade">
          <div className="sheet popup slip" role="dialog" aria-label={t("Receipt")}>
            <small>
              <Lotus />
              {fullyReturned(sale)
                ? t("RETURNED")
                : sale.refunded != null
                  ? t("PARTIAL RETURN")
                  : sale.cash + sale.transferred < sale.total
                    ? t("CREDIT SALE")
                    : t("PAID ·") + " " + t(methods[sale.payment_method])}
            </small>
            <Logo src={receiptProfile?.logo} />
            <h2>{receiptProfile?.name || store}</h2>
            {receiptProfile && (
              <p>{[receiptProfile.address, receiptProfile.phone].filter(Boolean).join(" · ")}</p>
            )}
            <p>
              {t("Receipt #")}
              {sale.id.slice(-8).toUpperCase()} · {date(sale.created_at)}
            </p>
            {sale.customer_name && <p>{sale.customer_name}</p>}
            {(JSON.parse(sale.lines) as Line[]).map((l) => (
              <div className="row" key={l.id}>
                <span>
                  {l.name}
                  <small>
                    {l.qty} × {paid(l.price)}
                  </small>
                </span>
                <span>{paid(l.price * l.qty)}</span>
              </div>
            ))}
            {sale.promo && (
              <p>
                {sale.promo} {t("· Discount −")}
                {paid(sale.discount)}
              </p>
            )}
            <div className="row">
              <strong>{t("Total")}</strong>
              <strong>{paid(sale.total)}</strong>
            </div>
            <p>
              {sale.payment_method !== "cash" ? (
                <>
                  {t(methods[sale.payment_method])} {paid(sale.transferred)} · {sale.payment_ref}
                </>
              ) : (
                <>
                  {t("Cash")}{" "}
                  {paid(sale.cash)} ·{" "}
                  {sale.cash < sale.total
                    ? t("Due at sale ") + paid(sale.total - sale.cash)
                    : t("Change ") + paid(sale.cash - sale.total)}
                </>
              )}
            </p>
            {sale.refunded != null && (
              <p>
                {t("Refund recorded ·")}
                {paid(sale.refunded)}
              </p>
            )}
            {buying && !fullyReturned(sale) && (
              <ReturnItems
                key={sale.id + "-" + sale.returned_gross}
                sale={sale}
                lines={JSON.parse(sale.lines) as Line[]}
                due={records?.collection?.find((row) => row.id === sale.id)?.due || 0}
                save={postAccount}
                done={(message) => {
                  receipt(undefined);
                  warn(message);
                }}
              />
            )}
            {notice && <div className="return-controls">{notice}</div>}
            {receiptProfile?.footer && <p>{receiptProfile.footer}</p>}
            <ReceiptActions close={() => {
              if (!canLeave()) return;
              receipt(undefined);
              if (scanned.current && !admin) lookupInput.current?.focus();
              scanned.current = false;
            }} />
          </div>
        </div>
      )}
    </fieldset>
  );
}
