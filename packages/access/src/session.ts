type User = { id: string; name: string };
export type Shop = {
  tenant_id?: string;
  id: string;
  name: string;
  status: string;
  slug?: string;
  code?: string;
};
type Membership = { id: string; tenant_id: string };
type Me = {
  change_required: boolean;
  role: string | null;
  user: User;
  tenant_name: string | null;
  memberships: Membership[];
};
type ConsoleData = { user: User; tenants: Shop[]; branches: Shop[] };
export type Workspace = {
  changeRequired?: boolean;
  userId: string;
  role: string;
  shops?: Shop[];
  name: string;
  store: string | null;
  memberships: Membership[];
  rows: Shop[];
};

export class SessionError extends Error {
  constructor(readonly status: number) {
    super(
      status === 409
        ? "Stock, price or record changed. Refresh and review before retrying."
        : status === 422
          ? "Check all required fields and use unique product or branch codes."
          : status === 403
            ? "Access denied for this branch."
            : status === 429
              ? "Too many sign-in attempts. Try again in a minute."
              : status === 401
                ? "Check your email and password for this workspace."
                : status === 419
                  ? "Your session expired. Please try again."
                  : "The service is unavailable. Check your connection and try again.",
    );
  }
}

export function session(api: string, platform: boolean) {
  const prefix = platform ? "/api/v1/platform" : "/api/v1";

  async function request<T>(
    path: string,
    data?: Record<string, unknown>,
    signal?: AbortSignal,
  ): Promise<T> {
    const headers = new Headers({ Accept: "application/json" });
    const options: RequestInit = { headers, credentials: "include", cache: "no-store", signal };
    if (data) {
      // The two apps use different session keys and share a browser cookie host.
      // Refresh the CSRF cookie from the correct API before each write.
      const csrf = await fetch(api + "/sanctum/csrf-cookie", options);
      if (!csrf.ok) throw new SessionError(csrf.status);
      const token = document.cookie.split("; ").find((item) => item.startsWith("XSRF-TOKEN="));
      if (!token) throw new SessionError(419);
      headers.set("X-XSRF-TOKEN", decodeURIComponent(token.slice("XSRF-TOKEN=".length)));
      headers.set("Content-Type", "application/json");
      options.method = "POST";
      options.body = JSON.stringify(data);
    }
    const res = await fetch(api + prefix + path, options);
    if (!res.ok) throw new SessionError(res.status);
    return res.json();
  }

  return {
    request,
    photoUrl: (branch: string, id: string, version: string) =>
      api + prefix + "/products/photo?" + new URLSearchParams({ branch, id, version }),
    login: (email: string, password: string) => request("/login", { email, password }),
    select: (membership_id: string) => request("/membership", { membership_id }),
    logout: () => request("/logout", {}),
    async workspace(signal?: AbortSignal): Promise<Workspace> {
      if (platform) {
        const data = await request<ConsoleData>("/tenants", undefined, signal);
        return {
          userId: data.user.id,
          role: "platform",
          name: data.user.name,
          store: null,
          memberships: [],
          rows: data.branches,
          shops: data.tenants,
        };
      }
      const me = await request<Me>("/me", undefined, signal);
      const rows =
        !me.change_required && me.tenant_name
          ? (await request<{ branches: Shop[] }>("/branches", undefined, signal)).branches
          : [];
      return {
        changeRequired: me.change_required,
        userId: me.user.id,
        role: me.role || "",
        name: me.user.name,
        store: me.tenant_name,
        memberships: me.memberships,
        rows,
      };
    },
  };
}
