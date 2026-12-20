import { trackDraft } from "./drafts";
import { useLanguage } from "./language";
import { useState, type FormEvent } from "react";
import { SessionError, type session } from "./session";

export type Profile = {
  id: string;
  name: string;
  address: string | null;
  phone: string | null;
  footer: string | null;
  logo: string | null;
  currency: string;
};
type Client = ReturnType<typeof session>;

export function amount(raw: string, currency: string) {
  const parts = raw.split(".");
  if (!/^\d+(\.\d{1,2})?$/.test(raw) || (currency === "MMK" && parts.length > 1)) return NaN;
  return currency === "MMK" ? Number(raw) : Number(parts[0] + (parts[1] || "").padEnd(2, "0"));
}
export function decimal(value: number, currency: string) {
  return currency === "MMK" ? String(value) : (value / 100).toFixed(2);
}
export function formatMoney(value: number, currency: string) {
  return currency === "MMK"
    ? value.toLocaleString("en-US") + " Ks"
    : (value / 100).toLocaleString("en-US", { style: "currency", currency });
}

type AccountProps = {
  client: Client;
  close: () => void;
  branch?: string;
  target?: { id: string; name: string };
  forced?: boolean;
  onCreated?: () => Promise<unknown>;
};
export function Account({ client, close, branch, target, forced, onCreated }: AccountProps) {
  const { t } = useLanguage();
  const [busy, wait] = useState(false);
  const [error, warn] = useState("");
  const [done, finish] = useState(false);
  const title = branch
    ? "Add staff"
    : target
      ? t("Reset password") + " · " + target.name
      : "Change password";
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const data = Object.fromEntries(new FormData(form));
    if (data.password !== data.password_confirmation) return warn(t("Passwords do not match."));
    if (data.password === data.current_password) return warn("Choose a different password.");
    if (new TextEncoder().encode(String(data.password)).length > 72)
      return warn("Use at most 72 bytes for the password.");
    wait(true);
    warn("");
    try {
      await client.request(branch ? "/staff" : "/password", { ...data, branch, membership: target?.id });
      form.reset();
      if (!target && !branch) {
        window.location.reload();
        return;
      }
      finish(true);
    } catch (e) {
      warn(
        e instanceof SessionError
          ? e.status === 422
            ? "Check the email, current password and new password."
            : e.status === 409
              ? "Check branch access or use a different staff email."
              : e.message
          : "Connection interrupted. Check account status before retrying.",
      );
    } finally {
      wait(false);
    }
  }
  return (
    <div className="shade">
      <form onChangeCapture={trackDraft} role="dialog" aria-label={t(title)} className="sheet popup" onSubmit={submit}>
        <h2>{t(title)}</h2>
        {done ? (
          <>
            <p>{t("Temporary password saved. Staff must change it at first sign-in.")}</p>
            <button
              type="button"
              onClick={() => {
                close();
                void onCreated?.();
              }}
            >
              {t("Done")}
            </button>
          </>
        ) : (
          <>
            {branch ? (
              <>
                <label>
                  {t("Full name")}
                  <input name="name" required maxLength={100} />
                </label>
                <label>
                  {t("Branch role")}{" "}
                  <select name="role">
                    <option value="cashier">{t("Cashier")}</option>
                    <option value="warehouse">{t("Warehouse")}</option>
                    <option value="manager">{t("Manager")}</option>
                  </select>
                </label>
              </>
            ) : (
              <p>
                {target
                  ? t("Confirm with your owner credentials. Staff will need to sign in again.")
                  : forced
                    ? t("Replace your temporary password to continue.")
                    : t("All sessions will end. Sign in again with the new password.")}
              </p>
            )}
            <label>
              {branch ? t("Staff email") : t("Your email")}
              <input type="email" name="email" required autoComplete={branch ? "off" : "username"} />
            </label>
            {!branch && (
              <label>
                {t("Your current password")}
                <input type="password" name="current_password" autoComplete="current-password" required />
              </label>
            )}
            <label>
              {t(branch || target ? "Temporary password" : "New password")}
              <input
                type="password"
                name="password"
                required
                minLength={12}
                maxLength={64}
                placeholder={t("12–64 characters")}
                autoComplete="new-password"
              />
            </label>
            <label>
              {t("Confirm password")}
              <input type="password" name="password_confirmation" autoComplete="new-password" required />
            </label>
            {error && <p role="alert">{t(error)}</p>}
            <button type="button" disabled={busy} onClick={close}>
              {forced ? t("Sign out") : t("Cancel")}
            </button>{" "}
            <button className="action" disabled={busy}>
              {branch ? t("Create account") : target ? t("Reset password") : t("Save and sign out")}
            </button>
          </>
        )}
      </form>
    </div>
  );
}

export function Logo({ src }: { src?: string | null }) {
  const { t } = useLanguage();
  return src ? (
    <span
      className="shop-logo"
      role="img"
      aria-label={t("Shop logo")}
      style={{ backgroundImage: "url(" + src + ")" }}
    />
  ) : null;
}

type SettingsProps = {
  profile?: Profile | null;
  store: string;
  products: { id: string; name: string; price: number; revision: number; barcode: string }[];
  save: (data: Record<string, unknown>) => void;
};
export function Settings({ profile, store, products, save }: SettingsProps) {
  const { t } = useLanguage();
  const initial = profile?.currency || "MMK";
  const [currency, select] = useState(initial);
  const [logo, setLogo] = useState(profile?.logo || null);
  const [error, warn] = useState("");
  const [loading, wait] = useState(false);
  async function upload(file?: File) {
    if (!file) return;
    wait(true);
    warn("");
    try {
      if (!["image/png", "image/jpeg"].includes(file.type) || file.size > 3000000) throw Error();
      const img = await createImageBitmap(file);
      const canvas = document.createElement("canvas");
      const scale = Math.min(1, 192 / Math.max(img.width, img.height));
      canvas.width = Math.max(1, Math.round(img.width * scale));
      canvas.height = Math.max(1, Math.round(img.height * scale));
      const ctx = canvas.getContext("2d")!;
      ctx.fillStyle = "white";
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      img.close();
      const src = canvas.toDataURL("image/jpeg", 0.82);
      if (src.length > 44000) throw Error();
      setLogo(src);
    } catch {
      warn("Select a smaller PNG or JPEG up to 3 MB.");
    } finally {
      wait(false);
    }
  }
  function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const data = new FormData(e.currentTarget);
    const prices =
      currency === initial
        ? []
        : products.map(({ id, revision }) => ({
            id,
            revision,
            price: amount(String(data.get(id)), currency),
          }));
    if (prices.some((p) => !Number.isSafeInteger(p.price) || p.price < 1))
      return warn("Enter a valid price for each product.");
    if (
      currency !== initial &&
      !confirm(t("Switch this branch to {currency} and apply the new prices?", { currency }))
    )
      return;
    save({
      profile_id: profile?.id ?? null,
      name: data.get("name"),
      address: data.get("address"),
      phone: data.get("phone"),
      footer: data.get("footer"),
      logo,
      currency,
      prices,
    });
  }
  return (
    <form onChangeCapture={trackDraft} onSubmit={submit} className="columns preferences">
      <div className="sheet">
        <h3>{t("Receipt details")}</h3>
        <label>
          {t("Shop name")}
          <input required name="name" maxLength={100} defaultValue={profile?.name ?? store} />
        </label>
        <label>
          {t("Phone")}
          <input name="phone" maxLength={40} defaultValue={profile?.phone || ""} />
        </label>
        <label>
          {t("Address")}
          <input name="address" maxLength={200} defaultValue={profile?.address || ""} />
        </label>
        <label>
          {t("Receipt footer")}
          <input name="footer" maxLength={160} defaultValue={profile?.footer || ""} />
        </label>
        <Logo src={logo} />
        <label>
          {t("Shop logo")}
          <input
            type="file"
            accept="image/png,image/jpeg"
            disabled={loading}
            onChange={(e) => {
              void upload(e.target.files?.[0]);
              e.target.value = "";
            }}
          />
        </label>
        {logo && (
          <button type="button" onClick={(event) => { if (event.currentTarget.form) event.currentTarget.form.dataset.unsaved = "true"; setLogo(null); }}>
            {t("Remove logo")}
          </button>
        )}
      </div>
      <div className="sheet">
        <h3>{t("Branch currency")}</h3>
        <label>
          {t("Currency")}{" "}
          <select value={currency} onChange={(e) => select(e.target.value)}>
            {["MMK", "THB", "USD"].map((c) => (
              <option key={c}>{c}</option>
            ))}
          </select>
        </label>
        <p>
          {t(
            "Changes apply to future sales at this branch. Previous receipts keep their original currency and details.",
          )}
        </p>
        {currency !== initial && products.length > 0 && (
          <div key={currency}>
            <h4>
              {t("Enter new prices in")}
              {currency}
            </h4>
            <p>{t("No automatic conversion. Refresh other registers after saving.")}</p>
            <p>{t("Close all shifts first. After changing currency, enter opening costs for remaining stock.")}</p>
            {products.map((p) => (
              <label key={p.id}>
                {p.name} · {p.barcode} · {formatMoney(p.price, initial)}
                <input
                  type="number"
                  name={p.id}
                  required
                  min={currency === "MMK" ? 1 : 0.01}
                  step={currency === "MMK" ? 1 : 0.01}
                  max={currency === "MMK" ? 100000000 : 1000000}
                />
              </label>
            ))}
          </div>
        )}
        {error && <p role="alert">{t(error)}</p>}
        <button className="action" disabled={loading}>
          {t("Save settings")}
        </button>
      </div>
    </form>
  );
}
