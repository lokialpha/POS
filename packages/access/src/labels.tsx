import { useLanguage } from "./language";
import { useState } from "react";
import JsBarcode from "jsbarcode";
import { formatMoney } from "./business";

type Item = { id: string; name: string; barcode: string; price: number; stock: number };
const formats = [
  { title: "A4 sheet · 60 × 35 mm", w: 60, h: 35, page: "A4", margin: 10 },
  { title: "Roll · 50 × 30 mm", w: 50, h: 30, page: "50mm 30mm", margin: 0 },
  { title: "Roll · 80 × 40 mm", w: 80, h: 40, page: "80mm 40mm", margin: 0 },
];

function encode(code: string) {
  const target: { encodings?: { data: string }[] } = {};
  if (!/^[A-Za-z0-9_-]+$/.test(code)) return "";
  JsBarcode(target, code, { format: "CODE128", displayValue: false });
  return target.encodings?.map((e) => e.data).join("") || "";
}

export function Labels({ products, currency }: { products: Item[]; currency: string }) {
  const { t } = useLanguage();
  const [count, setCount] = useState<Record<string, number>>({});
  const [query, search] = useState("");
  const [index, select] = useState(0);
  const [prices, show] = useState(true);
  const format = formats[index];
  const selected = products.filter((p) => count[p.id] > 0).map((p) => ({ ...p, bits: encode(p.barcode) }));
  const copies = selected.reduce((sum, p) => sum + count[p.id], 0);
  const overflow = selected.find((p) => !p.bits || (p.bits.length + 20) * 0.25 > format.w - 4);
  const valid = copies > 0 && copies <= 300 && !overflow;
  const visible = products.filter((p) =>
    (p.name + " " + p.barcode).toLowerCase().includes(query.trim().toLowerCase()),
  );
  return (
    <>
      <div className="columns label-tools">
        <section className="sheet">
          <h3>{t("Choose products")}</h3>
          <input
            type="search"
            aria-label={t("Find labels")}
            placeholder={t("Product or barcode")}
            value={query}
            onChange={(e) => search(e.target.value)}
          />
          <div className="label-picker">
            {!visible.length && <p>{t("No matching products.")}</p>}
            {visible.map((p) => (
              <div className="row" key={p.id}>
                <span>
                  {p.name}
                  <small>
                    {p.barcode} · {formatMoney(p.price, currency)}
                  </small>
                </span>
                <button
                  aria-label={t("Add label for ") + p.name}
                  onClick={() => setCount({ ...count, [p.id]: Math.min(300, (count[p.id] || 0) + 1) })}
                >
                  +
                </button>
                <input
                  aria-label={t("Copies for ") + p.name}
                  type="number"
                  min={0}
                  max={300}
                  value={count[p.id] || ""}
                  placeholder="0"
                  onChange={(e) =>
                    setCount({
                      ...count,
                      [p.id]: Math.min(300, Math.max(0, Math.floor(Number(e.target.value)))),
                    })
                  }
                />
              </div>
            ))}
          </div>
        </section>
        <section className="sheet">
          <h3>
            {t("Print labels ·")}
            {copies}
          </h3>
          <label>
            {t("Paper size")}
            <select value={index} onChange={(e) => select(Number(e.target.value))}>
              {formats.map((v, i) => (
                <option key={v.page} value={i}>
                  {t(v.title)}
                </option>
              ))}
            </select>
          </label>
          <label className="check-price">
            <input type="checkbox" checked={prices} onChange={(e) => show(e.target.checked)} />{" "}
            {t("Include price")}
          </label>
          <p>{t("Code 128 · Use actual size (100%) and turn off browser headers and footers.")}</p>
          {overflow && (
            <p role="alert">
              {overflow.name} {t("needs a wider label or shorter barcode.")}
            </p>
          )}
          {copies > 300 && <p role="alert">{t("Limit each batch to 300 labels.")}</p>}
          {!copies && <p>{t("Add copies to preview a label.")}</p>}
          <button className="action" disabled={!valid} onClick={() => window.print()}>
            {t("Print labels")}
          </button>{" "}
          <button onClick={() => setCount({})}>{t("Clear selection")}</button>
        </section>
      </div>
      {valid && (
        <>
          <style>
            {"@media print { @page { size: " + format.page + "; margin: " + format.margin + "mm; } }"}
          </style>
          <div className={"label-batch " + (index === 0 ? "sheets" : "roll")}>
            {selected.map((p) => {
              // Preserve a ten-module quiet zone on each side, including for leading zeros.
              const modules = p.bits.length + 20;
              const path = Array.from(p.bits, (bit, i) =>
                bit === "1" ? "M" + (i + 10) + " 0v40h1V0z" : "",
              ).join("");
              return Array.from({ length: count[p.id] }, (_, i) => (
                <div
                  className="stock-label"
                  key={p.id + "-" + i}
                  style={{ width: format.w + "mm", height: format.h + "mm" }}
                >
                  <b>{p.name}</b>
                  <svg
                    role="img"
                    aria-label={"Code 128 " + p.barcode}
                    viewBox={"0 0 " + modules + " 40"}
                    preserveAspectRatio="none"
                    style={{
                      width: Math.min(format.w - 4, modules * 0.5) + "mm",
                      height: format.h - 17 + "mm",
                    }}
                  >
                    <path fill="black" d={path} />
                  </svg>
                  <code>{p.barcode}</code>
                  {prices && <strong>{formatMoney(p.price, currency)}</strong>}
                </div>
              ));
            })}
          </div>
        </>
      )}
    </>
  );
}
