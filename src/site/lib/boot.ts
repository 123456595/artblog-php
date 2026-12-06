/*
 |--------------------------------------------------------------------------
 | 首屏加载页：静态 HTML 由 shell.php 注入，这里只负责显隐与请求就绪追踪
 |--------------------------------------------------------------------------
 */

const listeners = new Set<() => void>();
let pending = 0;

export function beginRequest(): void {
  pending += 1;
}

export function endRequest(): void {
  if (pending > 0) pending -= 1;
  listeners.forEach((fn) => fn());
}

export function pendingRequests(): number {
  return pending;
}

export function onRequestsSettled(fn: () => void): () => void {
  listeners.add(fn);
  return () => {
    listeners.delete(fn);
  };
}

function loaderEl(): HTMLElement | null {
  return document.getElementById('boot-loader');
}

export function revealBootLoader(): void {
  const el = loaderEl();
  if (!el) return;
  el.classList.remove('is-done');
  el.removeAttribute('aria-hidden');
  el.setAttribute('aria-busy', 'true');
}

export function finishBootLoader(): void {
  const el = loaderEl();
  if (!el) return;
  el.classList.add('is-done');
  el.setAttribute('aria-busy', 'false');
  el.setAttribute('aria-hidden', 'true');
}

/** 站点名来自 /api/site，拿到前保持中性占位词 */
export function setBootSiteName(name: string): void {
  const el = document.getElementById('boot-site-name');
  if (!el) return;
  const value = name.trim();
  if (value !== '') el.textContent = value;
}

export function setBootRoute(pathname: string): void {
  const el = document.getElementById('boot-route');
  if (!el) return;
  el.textContent = `ROUTE / ${pathname === '/' ? 'HOME' : pathname.replace(/^\//, '').toUpperCase()}`;
}
