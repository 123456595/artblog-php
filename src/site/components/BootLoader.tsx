import { useCallback, useEffect, useRef } from 'react';
import { useLocation } from 'react-router-dom';
import { useSite } from '../siteData';
import {
  finishBootLoader,
  onRequestsSettled,
  pendingRequests,
  revealBootLoader,
  setBootRoute,
  setBootSiteName,
} from '../lib/boot';

const MIN_VISIBLE_MS = 300;
const MAX_VISIBLE_MS = 6000;

export default function BootLoader() {
  const { pathname } = useLocation();
  const { site, error } = useSite();
  const startedAt = useRef(0);
  const done = useRef(true);
  const fadeTimer = useRef<number | undefined>(undefined);
  const maxTimer = useRef<number | undefined>(undefined);
  const checkReady = useRef<() => void>(() => {});

  const complete = useCallback(() => {
    if (done.current) return;
    done.current = true;
    const wait = Math.max(0, MIN_VISIBLE_MS - (performance.now() - startedAt.current));
    window.clearTimeout(fadeTimer.current);
    fadeTimer.current = window.setTimeout(finishBootLoader, wait);
  }, []);

  /* 路由切换：立刻重新显示；6 秒兜底强制淡出 */
  useEffect(() => {
    done.current = false;
    startedAt.current = performance.now();
    revealBootLoader();
    setBootRoute(pathname);
    window.clearTimeout(fadeTimer.current);
    window.clearTimeout(maxTimer.current);
    maxTimer.current = window.setTimeout(() => {
      done.current = true;
      finishBootLoader();
    }, MAX_VISIBLE_MS);
    /* 等本轮渲染的子组件请求登记完再判定一次，避免无请求路由空等 */
    const kick = window.setTimeout(() => checkReady.current(), 0);
    return () => {
      window.clearTimeout(fadeTimer.current);
      window.clearTimeout(maxTimer.current);
      window.clearTimeout(kick);
    };
  }, [pathname]);

  /* 站点名动态更新 */
  useEffect(() => {
    if (site?.meta.name) setBootSiteName(site.meta.name);
  }, [site]);

  /* 站点数据 + 本页接口全部就绪后淡出（最少停留 300ms） */
  useEffect(() => {
    const check = () => {
      if (done.current) return;
      if (!site && !error) return;
      if (pendingRequests() > 0) return;
      complete();
    };
    checkReady.current = check;
    const off = onRequestsSettled(check);
    check();
    return off;
  }, [site, error, complete]);

  return null;
}
