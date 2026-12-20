"use client";
import { useLanguage, LanguageSelect } from "./language";

import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { Lotus, Riverside } from "./ornaments";
import { Account } from "./business";
import { Dashboard } from "./dashboard";
import { session, SessionError, type Workspace } from "./session";

type Props = { mode: "pos" | "console"; api: string };

export function Access({ mode, api }: Props) {
  const { t } = useLanguage();
  const platform = mode === "console";
  const client = useMemo(() => session(api, platform), [api, platform]);
  const [workspace, setWorkspace] = useState<Workspace | null>(null);
  const [busy, setBusy] = useState(true);
  const [message, setMessage] = useState("");
  const [showPassword, setShowPassword] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    client
      .workspace(controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setWorkspace(data);
      })
      .catch((error) => {
        if (!controller.signal.aborted && error.status !== 401)
          setMessage("Could not reach the server. Try signing in again.");
      })
      .finally(() => {
        if (!controller.signal.aborted) setBusy(false);
      });
    return () => controller.abort();
  }, [client]);

  async function run(action: () => Promise<unknown>, logout = false) {
    setBusy(true);
    setMessage("");
    try {
      await action();
      setWorkspace(logout ? null : await client.workspace());
      setShowPassword(false);
    } catch (error) {
      const expired = error instanceof SessionError && error.status === 401 && workspace;
      if (expired) setWorkspace(null);
      setMessage(
        expired
          ? t("Your session ended. Sign in again.")
          : error instanceof SessionError
            ? error.message
            : t("Connection failed. Please try again."),
      );
    } finally {
      setBusy(false);
    }
  }

  function signIn(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const email = String(form.get("email")).trim();
    const password = String(form.get("password"));
    void run(() => client.login(email, password));
  }

  const expire = useCallback(() => setWorkspace(null), []);
  if (workspace?.changeRequired)
    return (
      <main className="desk cashier">
        <LanguageSelect />
        <Account client={client} forced close={() => run(() => client.logout(), true)} />
      </main>
    );
  if (workspace && (platform || workspace.store)) {
    return (
      <Dashboard
        workspace={workspace}
        platform={platform}
        client={client}
        reload={() => run(async () => {})}
        logout={() => run(() => client.logout(), true)}
        expired={expire}
        error={t(message)}
      />
    );
  }

  const label = platform ? "Platform console" : "Point of sale";
  return (
    <main className={"ace " + mode}>
      <section className="ace-card">
        <header>
          <div className="ace-brand">
            <Lotus />
            Ace POS
          </div>
          <Riverside />
          <div className="ace-caption">
            <div className="thai" lang="th">
              สวัสดี
            </div>
            <h1>{t(label)}</h1>
            <p>{platform ? t("Store directory and platform access") : t("Store and branch access")}</p>
          </div>
        </header>
        <div className="ace-panel" aria-busy={busy}>
          <LanguageSelect />
          {workspace ? (
            <>
              <div className="ace-eyebrow">{workspace.name}</div>
              <h2>{t("Select a store")}</h2>
              <div className="ace-directory">
                {workspace.memberships.map((m) => (
                  <button key={m.id} disabled={busy} onClick={() => run(() => client.select(m.id))}>
                    {t("Store")} {m.tenant_id.slice(-8)} <span aria-hidden="true">→</span>
                  </button>
                ))}
                {!workspace.memberships.length && <p>{t("No stores available.")}</p>}
              </div>
              <button
                className="ace-secondary"
                disabled={busy}
                onClick={() => run(() => client.logout(), true)}
              >
                {t("Sign out")}
              </button>
            </>
          ) : (
            <>
              <div className="ace-eyebrow">{platform ? t("Administrator") : t("Store team & owners")}</div>
              <h2>{t("Welcome back")}</h2>
              <p>{t(platform ? "Sign in to your console." : "Sign in to your store.")}</p>
              <form onSubmit={signIn}>
                <label htmlFor="email">{t("Email address")}</label>
                <input
                  id="email"
                  name="email"
                  type="email"
                  autoComplete="username"
                  autoCapitalize="none"
                  placeholder="you@example.com"
                  required
                />
                <label htmlFor="password">{t("Password")}</label>
                <div className="ace-password">
                  <input
                    id="password"
                    name="password"
                    type={showPassword ? "text" : "password"}
                    placeholder={t("Enter your password")}
                    autoComplete="current-password"
                    required
                  />
                  <button
                    type="button"
                    aria-pressed={showPassword}
                    aria-label={t("Show password")}
                    onClick={() => setShowPassword((value) => !value)}
                  >
                    {showPassword ? t("Hide") : t("Show")}
                  </button>
                </div>
                <button className="ace-primary" disabled={busy}>
                  {busy ? t("Please wait…") : t("Sign in")} <span aria-hidden="true">→</span>
                </button>
              </form>
            </>
          )}
          {message && (
            <p className="ace-message" role="alert">
              {t(message)}
            </p>
          )}
        </div>
      </section>
    </main>
  );
}
