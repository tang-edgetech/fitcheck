"use client";

import { API_BASE } from "./api";

/**
 * Public-site analytics beacon. No cookies: the API recognises a visitor by a keyed hash of IP and browser.
 * The tab's session id lives in sessionStorage (gone when the tab closes). Failures are ignored.
 */
const SID_KEY = "fitcheck-sid";
let memorySid = "";

function sessionId() {
  const make = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), (b) => b.toString(36).padStart(2, "0")).join("").slice(0, 20);
  try {
    let s = sessionStorage.getItem(SID_KEY);
    if (!s) { s = make(); sessionStorage.setItem(SID_KEY, s); }
    return s;
  } catch {
    return (memorySid ||= make());
  }
}

type Event =
  | { e: "pageview" }
  | { e: "test"; t: string; g?: string; view?: string; size?: string };

export function track(ev: Event) {
  try {
    const body = JSON.stringify({
      ...ev,
      sid: sessionId(),
      h: location.host,
      p: location.pathname + location.search,
      r: ev.e === "pageview" ? document.referrer || undefined : undefined,
      s: `${screen.width}x${screen.height}`,
      v: `${innerWidth}x${innerHeight}`,
      l: navigator.language,
    });
    // text/plain + no credentials: a "simple" request, so no CORS preflight and no cookies
    fetch(API_BASE + "/api/public/collect", { method: "POST", body, keepalive: true, credentials: "omit", headers: { "Content-Type": "text/plain" } }).catch(() => {});
  } catch { /* analytics never breaks the page */ }
}
