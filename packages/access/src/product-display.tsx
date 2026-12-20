import { useRef, useState, useSyncExternalStore } from "react";
import { useLanguage } from "./language";
import { Mark } from "./ornaments";

const favoritesChanged = "ace-favorites-changed";
const maximumFavorites = 8;

function subscribe(notify: () => void) {
  window.addEventListener(favoritesChanged, notify);
  window.addEventListener("storage", notify);
  return () => {
    window.removeEventListener(favoritesChanged, notify);
    window.removeEventListener("storage", notify);
  };
}

function readFavorites(key: string): string[] {
  const values: unknown = JSON.parse(localStorage.getItem(key) ?? "[]");
  return Array.isArray(values) ? values.filter((value): value is string => typeof value === "string") : [];
}

export function useFavorites(key: string) {
  const saved = useSyncExternalStore(
    subscribe,
    () => {
      try {
        return JSON.stringify(readFavorites(key));
      } catch {
        return "[]";
      }
    },
    () => "[]",
  );

  function toggle(id: string, knownIds: string[]) {
    try {
      const current = readFavorites(key).filter((value) => knownIds.includes(value));
      const exists = current.includes(id);
      if (!exists && current.length >= maximumFavorites)
        return "Favorites are full. Unstar a product first.";
      const next = exists ? current.filter((value) => value !== id) : [...current, id];
      localStorage.setItem(key, JSON.stringify(next));
      window.dispatchEvent(new Event(favoritesChanged));
      return "";
    } catch {
      return "Favorites could not be saved in this browser.";
    }
  }
  return { ids: JSON.parse(saved) as string[], toggle };
}

export function ProductPhoto({
  src,
  category,
  compact,
}: {
  src?: string;
  category: string;
  compact?: boolean;
}) {
  const [failed, fail] = useState(false);
  return (
    <div className={"product-photo" + (compact ? " compact-photo" : "")} data-category={category}>
      {src && !failed ? (
        // Photos come from the authenticated branch API or the local file preview.
        // eslint-disable-next-line @next/next/no-img-element
        <img
          src={src}
          crossOrigin={src.startsWith("data:") ? undefined : "use-credentials"}
          alt=""
          loading={compact ? "eager" : "lazy"}
          decoding="async"
          onError={() => fail(true)}
        />
      ) : (
        <Mark name={category} />
      )}
    </div>
  );
}

async function preparePhoto(file: File) {
  if (!["image/png", "image/jpeg", "image/webp"].includes(file.type) || file.size > 8_000_000)
    throw new Error("invalid image");
  const bitmap = await createImageBitmap(file);
  try {
    const ratio = Math.min(1, 560 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.max(1, Math.round(bitmap.width * ratio));
    canvas.height = Math.max(1, Math.round(bitmap.height * ratio));
    const context = canvas.getContext("2d");
    if (!context) throw new Error("canvas unavailable");
    context.fillStyle = "#fff";
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    for (const quality of [0.86, 0.72, 0.55]) {
      const result = canvas.toDataURL("image/jpeg", quality);
      if (result.length <= 100000) return result;
    }
    throw new Error("file too large");
  } finally {
    bitmap.close();
  }
}

export function PhotoEditor({
  src,
  category,
  onBusy,
}: {
  src?: string;
  category: string;
  onBusy: (value: boolean) => void;
}) {
  const { t } = useLanguage();
  const [staged, stage] = useState<string | null>();
  const [busy, wait] = useState(false);
  const [error, warn] = useState("");
  const input = useRef<HTMLInputElement>(null);
  const preview = staged === undefined ? src : (staged ?? undefined);

  async function choose(file?: File) {
    if (!file) return;
    wait(true);
    onBusy(true);
    warn("");
    try {
      stage(await preparePhoto(file));
    } catch {
      warn("Choose a PNG, JPEG or WebP photo up to 8 MB.");
    } finally {
      wait(false);
      onBusy(false);
      if (input.current) input.current.value = "";
    }
  }

  return (
    <div className="photo-editor">
      <ProductPhoto key={preview || "empty"} src={preview} category={category} compact />
      <div>
        <label>
          {t("Product photo")}
          <input
            ref={input}
            type="file"
            accept="image/png,image/jpeg,image/webp"
            disabled={busy}
            onChange={(e) => void choose(e.target.files?.[0])}
          />
        </label>
        {preview && (
          <button
            type="button"
            disabled={busy}
            onClick={() => {
              stage(src ? null : undefined);
              warn("");
            }}
          >
            {t("Remove photo")}
          </button>
        )}
        {staged !== undefined && src && (
          <button
            type="button"
            disabled={busy}
            onClick={() => {
              stage(undefined);
              warn("");
            }}
          >
            {t("Undo photo change")}
          </button>
        )}
        {busy && <small role="status">{t("Preparing…")}</small>}
        {error && <p role="alert">{t(error)}</p>}
        {staged !== undefined && <input type="hidden" name="photo" value={staged ?? ""} />}
      </div>
    </div>
  );
}
