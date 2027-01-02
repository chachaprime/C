export const API_BASE = (process.env.NEXT_PUBLIC_API_BASE_URL || "https://chachaprime.com/api").replace(/\/$/, "");

export type ApiError = { message?: string; errors?: Record<string, string[]> };

export async function apiRequest<T>(path: string, options: RequestInit = {}, token?: string): Promise<T> {
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  if (!(options.body instanceof FormData)) headers.set("Content-Type", "application/json");
  if (token) headers.set("Authorization", `Bearer ${token}`);
  const response = await fetch(`${API_BASE}/v1${path}`, { ...options, headers, cache: "no-store" });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = data as ApiError;
    const details = error.errors ? Object.values(error.errors).flat().join(" ") : "";
    throw new Error(details || error.message || `Request failed (${response.status})`);
  }
  return data as T;
}

export function saveSession(token: string, user?: unknown) {
  sessionStorage.setItem("chacha_token", token);
  if (user) sessionStorage.setItem("chacha_user", JSON.stringify(user));
}
export function getSession() {
  return typeof window === "undefined" ? null : sessionStorage.getItem("chacha_token");
}
