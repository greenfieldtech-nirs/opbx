/**
 * The page a signed-out user asked for, kept until they arrive there after sign-in (SR-45).
 * sessionStorage, because social sign-in leaves the app and comes back.
 */

const KEY = 'opbx_return_to';
const DEFAULT_PATH = '/ui/dashboard';
const SIGN_IN_PAGE = /^\/ui\/(login|register|invite|auth)([/?#]|$)/i;

// Only our own pages: anything else would be an open redirect.
function isSafe(path: string): boolean {
  try {
    const decoded = decodeURIComponent(path);
    return (
      decoded.startsWith('/ui/') &&
      !decoded.includes('//') &&
      !decoded.includes('\\') &&
      !SIGN_IN_PAGE.test(decoded)
    );
  } catch {
    return false; // malformed percent-encoding
  }
}

export function saveReturnTo({ pathname, search, hash }: { pathname: string; search: string; hash: string }): void {
  const path = pathname + search + hash;
  if (isSafe(path)) {
    sessionStorage.setItem(KEY, path);
  }
}

export function readReturnTo(): string {
  const path = sessionStorage.getItem(KEY);
  return path && isSafe(path) ? path : DEFAULT_PATH;
}

export function clearReturnTo(): void {
  sessionStorage.removeItem(KEY);
}
