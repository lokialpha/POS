import { useState } from "react";
import { useLanguage } from "./language";

const key = "ace.receipt.paper.v1";

function preference() {
  try {
    const width = localStorage.getItem(key);
    if (width === "58" || width === "80") return width;
  } catch {
    // Printing still works when the browser disallows storage.
  }
  return "auto";
}

export function ReceiptActions({ close }: { close: () => void }) {
  const { t } = useLanguage();
  const [width, setWidth] = useState<string>(preference);

  function choose(value: string) {
    setWidth(value);
    try {
      localStorage.setItem(key, value);
    } catch {
      // Use this setting for the current receipt only.
    }
  }

  return (
    <div className="receipt-actions" data-paper={width}>
      <label>
        {t("Receipt paper")}
        <select value={width} onChange={(e) => choose(e.target.value)}>
          <option value="auto">{t("Printer default")}</option>
          <option value="58">58 mm</option>
          <option value="80">80 mm</option>
        </select>
      </label>
      {width !== "auto" && <small>{t("Match the roll size in the print dialog and use 100% scale.")}</small>}
      <div>
        <button type="button" onClick={close}>{t("Close")}</button>
        <button type="button" className="action" onClick={() => window.print()}>
          {t("Print receipt")}
        </button>
      </div>
    </div>
  );
}
