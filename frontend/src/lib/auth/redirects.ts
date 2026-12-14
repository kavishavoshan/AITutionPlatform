import type { SessionEndReason } from "@/types/auth";

export const LOGIN_PATH = "/login";
export const WORKSPACES_PATH = "/workspaces";
export const PLATFORM_ADMIN_PATH = "/platform-admin";
export const CHANGE_PASSWORD_PATH = "/change-password";

export const RETURN_TO_PARAM = "returnTo";
export const REASON_PARAM = "reason";

const MAX_RETURN_TO_LENGTH = 2048;
const INTERNAL_ORIGIN = "http://internal.invalid";

/** Paths that must never be used as a post-login destination. */
const DISALLOWED_RETURN_PATHS = [LOGIN_PATH];

/**
 * Returns a safe same-origin relative path, or null.
 *
 * Rejects absolute URLs, protocol-relative URLs (//evil.example), backslash
 * tricks (/\evil.example), encoded or raw control characters, and the login
 * page itself (to prevent redirect loops).
 */
export function sanitizeReturnTo(value: unknown): string | null {
  if (typeof value !== "string" || value.length === 0 || value.length > MAX_RETURN_TO_LENGTH) {
    return null;
  }

  if (!value.startsWith("/") || value.startsWith("//") || value.includes("\\")) {
    return null;
  }

  if (/[\u0000-\u001F\u007F]/.test(value) || /%(?:0[0-9a-f]|1[0-9a-f]|7f)/i.test(value)) {
    return null;
  }

  let url: URL;

  try {
    url = new URL(value, INTERNAL_ORIGIN);
  } catch {
    return null;
  }

  if (url.origin !== INTERNAL_ORIGIN) {
    return null;
  }

  // Re-check the normalised pathname: "/./\\" or "/%2F" style tricks.
  if (url.pathname.startsWith("//")) {
    return null;
  }

  if (
    DISALLOWED_RETURN_PATHS.some(
      (path) => url.pathname === path || url.pathname.startsWith(`${path}/`),
    )
  ) {
    return null;
  }

  return `${url.pathname}${url.search}${url.hash}`;
}

export function buildLoginPath(options: {
  returnTo?: string | null;
  reason?: SessionEndReason | null;
}): string {
  const params = new URLSearchParams();
  const returnTo = sanitizeReturnTo(options.returnTo);

  if (returnTo) {
    params.set(RETURN_TO_PARAM, returnTo);
  }

  if (options.reason) {
    params.set(REASON_PARAM, options.reason);
  }

  const query = params.toString();

  return query ? `${LOGIN_PATH}?${query}` : LOGIN_PATH;
}

export function parseSessionEndReason(value: string | null): SessionEndReason | null {
  return value === "expired" || value === "signed_out" ? value : null;
}
