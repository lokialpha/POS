export type OfflineSale = {
  branch: string;
  request_id: string;
  currency: string;
  cash: number;
  items: { id: string; qty: number; price: number }[];
};

export type QueuedSale = { payload: OfflineSale; savedAt: string; refundedAt?: string };

export const offlineLimit = 100;

export function readQueue(key: string): QueuedSale[] {
  const raw = localStorage.getItem(key);
  if (!raw) return [];
  const entries: QueuedSale[] = JSON.parse(raw);
  if (
    !Array.isArray(entries) ||
    entries.some((entry) => !entry?.payload?.request_id || !entry.payload.items?.length)
  ) {
    throw new Error("Cannot read offline sales");
  }
  return entries;
}

export function writeQueue(key: string, entries: QueuedSale[]) {
  if (entries.length) localStorage.setItem(key, JSON.stringify(entries));
  else localStorage.removeItem(key);
}

export function reservedStock(entries: QueuedSale[]) {
  const counts = new Map<string, number>();
  for (const { payload } of entries) {
    for (const item of payload.items) counts.set(item.id, (counts.get(item.id) ?? 0) + item.qty);
  }
  return counts;
}

export function queuedTotal(entry: QueuedSale) {
  return entry.payload.items.reduce((sum, item) => sum + item.price * item.qty, 0);
}
