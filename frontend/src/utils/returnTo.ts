/**
 * The page a signed-out user asked for, kept until they arrive there after sign-in (SR-45).
 * sessionStorage, because social sign-in leaves the app and comes back.
 */

const KEY = 'opbx_return_to';
const DEFAULT_PATH = '/ui/dashboard';
const SIGN_IN_PAGE = /^\/ui\/(login|register|invite|auth)([/?#]|$)/i;

// A 401 that arrives while the user signs out must not store the page they are leaving.
let signingOut = false;

// The router resolves dot segments and drops tabs, which could turn a checked path into another one.
function isUnchangedByBrowser(path: string): boolean {
  const url = new URL(path, window.location.origin);
  return url.origin === window.location.origin && url.pathname + url.search + url.hash === path;
}

// Only our own pages: anything else would be an open redirect.
function isSafe(path: string): boolean {
  try {
    const decoded = decodeURIComponent(path);
    return (
      decoded.startsWith('/ui/') &&
      !decoded.includes('//') &&
      !decoded.includes('\\') &&
      !SIGN_IN_PAGE.test(decoded) &&
      isUnchangedByBrowser(path)
    );
  } catch {
    return false; // malformed percent-encoding or address
  }
}

export function saveReturnTo({ pathname, search, hash }: { pathname: string; search: string; hash: string }): void {
  if (signingOut) {
    return;
  }
  const path = pathname + search + hash;
  if (isSafe(path)) {
    sessionStorage.setItem(KEY, path);
  } else {
    clearReturnTo(); // the newer request wins over an older stored page
  }
}

export function readReturnTo(): string {
  const path = sessionStorage.getItem(KEY);
  return path && isSafe(path) ? path : DEFAULT_PATH;
}

export function clearReturnTo(): void {
  sessionStorage.removeItem(KEY);
}

export function beginSignOut(): void {
  signingOut = true;
}

export function endSignOut(): void {
  signingOut = false;
  clearReturnTo();
}
