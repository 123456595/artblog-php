/**
 * 全站共用的滚动帧调度器：
 * 只挂一对 scroll / resize 监听，所有订阅者合并到同一帧里执行，
 * 避免多个组件各自 rAF 抢帧。
 */
type Cb = () => void;

const subs = new Set<Cb>();
let frame = 0;

const run = () => {
  frame = 0;
  subs.forEach((cb) => cb());
};

const schedule = () => {
  if (frame) return;
  frame = requestAnimationFrame(run);
};

export function onScrollFrame(cb: Cb): () => void {
  subs.add(cb);
  if (subs.size === 1) {
    window.addEventListener('scroll', schedule, { passive: true });
    window.addEventListener('resize', schedule);
  }
  return () => {
    subs.delete(cb);
    if (subs.size > 0) return;
    window.removeEventListener('scroll', schedule);
    window.removeEventListener('resize', schedule);
    if (frame) {
      cancelAnimationFrame(frame);
      frame = 0;
    }
  };
}
