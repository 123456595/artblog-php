import { useEffect, useRef, useState } from 'react';

/**
 * 先显示极小缩略图（模糊占位），进入视口后再懒加载正式图并淡入。
 * 没有 preview 的旧图直接懒加载原图。
 */
export default function SmartImage({
  src,
  preview,
  alt,
  className = '',
}: {
  src: string;
  preview: string | null;
  alt: string;
  className?: string;
}) {
  const ref = useRef<HTMLSpanElement>(null);
  const [inView, setInView] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [previewFailed, setPreviewFailed] = useState(false);

  useEffect(() => {
    setInView(false);
    setLoaded(false);
    setPreviewFailed(false);
    const el = ref.current;
    if (!el) return;
    if (typeof IntersectionObserver === 'undefined') {
      setInView(true);
      return;
    }
    const io = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setInView(true);
          io.disconnect();
        }
      },
      { rootMargin: '320px 0px' },
    );
    io.observe(el);
    return () => io.disconnect();
  }, [src]);

  return (
    <span ref={ref} className={`smart-img ${className}`}>
      {preview && !previewFailed && (
        <img
          className={`smart-img-preview ${loaded ? 'is-hidden' : ''}`}
          src={preview}
          alt=""
          aria-hidden="true"
          draggable={false}
          onError={() => setPreviewFailed(true)}
        />
      )}
      {inView && (
        <img
          className={`smart-img-main ${loaded ? 'is-loaded' : ''}`}
          src={src}
          alt={alt}
          loading="lazy"
          decoding="async"
          draggable={false}
          onLoad={() => setLoaded(true)}
        />
      )}
    </span>
  );
}
