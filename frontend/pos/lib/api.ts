export function getApiBaseUrl(): string {
  const value = process.env.NEXT_PUBLIC_API_BASE_URL?.trim();

  if (!value) {
    throw new Error(
      "NEXT_PUBLIC_API_BASE_URL is not configured. Set it to the Laravel API origin, for example http://127.0.0.1:18080.",
    );
  }

  return value.replace(/\/$/, "");
}
