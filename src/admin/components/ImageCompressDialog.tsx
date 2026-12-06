import { useEffect, useState } from 'react';
import { Icon, Loading, Modal, Notice, formatSize } from './ui';

type PresetId = 'high' | 'balanced' | 'small';

interface Preset {
  id: PresetId;
  label: string;
  detail: string;
  max: number;
  quality: number;
}

const PRESETS: Preset[] = [
  { id: 'high', label: '高清', detail: '细节优先', max: 2400, quality: 0.86 },
  { id: 'balanced', label: '标准', detail: '推荐', max: 1800, quality: 0.78 },
  { id: 'small', label: '轻量', detail: '省流量', max: 1280, quality: 0.66 },
];

const TINY_MAX = 280;
const TINY_QUALITY = 0.5;

interface Option extends Preset {
  url: string;
  width: number;
  height: number;
  size: number;
  blob: Blob;
}

/** 前端压缩预览：3 档质量/尺寸，用户选一档后返回 WebP Blob */
export default function ImageCompressDialog({
  file,
  index,
  total,
  onConfirm,
  onCancel,
}: {
  file: File;
  index?: number;
  total?: number;
  onConfirm: (blob: Blob, name: string, width: number, height: number, preview: Blob) => void;
  onCancel: () => void;
}) {
  const [options, setOptions] = useState<Option[]>([]);
  const [selected, setSelected] = useState<PresetId>('balanced');
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState('');
  const [tiny, setTiny] = useState<Blob | null>(null);
  const [tinySize, setTinySize] = useState(0);

  useEffect(() => {
    let cancelled = false;
    let source: ImageBitmap | HTMLImageElement | null = null;
    const urls: string[] = [];

    setBusy(true);
    setError('');
    setOptions([]);
    setSelected('balanced');
    setTiny(null);
    setTinySize(0);

    (async () => {
      source = await loadSource(file);
      const width = source instanceof HTMLImageElement ? source.naturalWidth : source.width;
      const height = source instanceof HTMLImageElement ? source.naturalHeight : source.height;
      if (!width || !height) throw new Error('无法读取图片尺寸');

      const out: Option[] = [];
      for (const preset of PRESETS) {
        if (cancelled) return;
        const scale = Math.min(1, preset.max / Math.max(width, height));
        const cw = Math.max(1, Math.round(width * scale));
        const ch = Math.max(1, Math.round(height * scale));
        const canvas = document.createElement('canvas');
        canvas.width = cw;
        canvas.height = ch;
        const ctx = canvas.getContext('2d');
        if (!ctx) throw new Error('浏览器不支持 Canvas');
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(source as CanvasImageSource, 0, 0, cw, ch);
        const blob = await canvasToBlob(canvas, preset.quality);
        if (blob.type !== 'image/webp') {
          throw new Error('当前浏览器不支持 WebP 编码，请更换浏览器');
        }
        const url = URL.createObjectURL(blob);
        urls.push(url);
        out.push({ ...preset, url, width: cw, height: ch, size: blob.size, blob });
        await new Promise((r) => window.setTimeout(r, 0));
      }

      const tinyBlob = await makeTinyPreview(source as CanvasImageSource, width, height);
      if (!cancelled) {
        setOptions(out);
        setTiny(tinyBlob);
        setTinySize(tinyBlob.size);
        setBusy(false);
      }
    })().catch((err: unknown) => {
      if (!cancelled) {
        setError(err instanceof Error ? err.message : '压缩失败，请重试');
        setBusy(false);
      }
    });

    return () => {
      cancelled = true;
      urls.forEach((url) => URL.revokeObjectURL(url));
      if (source && 'close' in source && typeof source.close === 'function') {
        source.close();
      } else if (source instanceof HTMLImageElement) {
        URL.revokeObjectURL(source.src);
      }
    };
  }, [file]);

  const pick = options.find((o) => o.id === selected) ?? null;

  const confirm = () => {
    if (!pick || !tiny) return;
    const base = file.name.replace(/\.[^.]+$/, '') || 'image';
    onConfirm(pick.blob, `${base}.webp`, pick.width, pick.height, tiny);
  };

  return (
    <Modal
      title={`图片压缩${total && total > 1 ? ` · ${(index ?? 0) + 1}/${total}` : ''}`}
      onClose={onCancel}
      large
      footer={
        <>
          <button className="btn btn-ghost btn-sm" onClick={onCancel}>
            取消
          </button>
          <button className="btn btn-primary btn-sm" onClick={confirm} disabled={busy || !pick || !tiny}>
            上传所选档位
          </button>
        </>
      }
    >
      <div className="compress-head">
        <span className="mono">{file.name}</span>
        <span className="mono">原图 {formatSize(file.size)}</span>
      </div>
      {error ? (
        <Notice kind="err">{error}</Notice>
      ) : busy ? (
        <Loading text="正在生成压缩预览" />
      ) : (
        <>
          <div className="compress-grid">
            {options.map((opt) => (
              <button
                key={opt.id}
                type="button"
                className={`compress-card ${selected === opt.id ? 'selected' : ''}`}
                onClick={() => setSelected(opt.id)}
              >
                <span className="compress-preview">
                  <img src={opt.url} alt={`${opt.label}预览`} />
                </span>
                <span className="compress-title">
                  {opt.label}
                  <em>{opt.detail}</em>
                </span>
                <span className="compress-meta mono">
                  {opt.width}×{opt.height} · {formatSize(opt.size)}
                </span>
                <span className="compress-ratio mono">
                  质量 {Math.round(opt.quality * 100)}%
                </span>
                {selected === opt.id && (
                  <span className="compress-check">
                    <Icon name="eye" size={12} />
                  </span>
                )}
              </button>
            ))}
          </div>
          <div className="field-hint" style={{ marginTop: 12 }}>
            上传时会统一转为 WebP，原图不会保存在服务器上；同时附带 {formatSize(tinySize)} 的
            {TINY_MAX}px 极小预览图，用于加载占位。图片越大处理越久，请稍候。
          </div>
        </>
      )}
    </Modal>
  );
}

async function makeTinyPreview(
  source: CanvasImageSource,
  width: number,
  height: number,
): Promise<Blob> {
  const scale = Math.min(1, TINY_MAX / Math.max(width, height));
  const tw = Math.max(1, Math.round(width * scale));
  const th = Math.max(1, Math.round(height * scale));
  const canvas = document.createElement('canvas');
  canvas.width = tw;
  canvas.height = th;
  const ctx = canvas.getContext('2d');
  if (!ctx) throw new Error('浏览器不支持 Canvas');
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(source, 0, 0, tw, th);
  const blob = await canvasToBlob(canvas, TINY_QUALITY);
  if (blob.type !== 'image/webp') {
    throw new Error('当前浏览器不支持 WebP 编码，请更换浏览器');
  }
  return blob;
}

function canvasToBlob(canvas: HTMLCanvasElement, quality: number): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob(
      (blob) => (blob ? resolve(blob) : reject(new Error('图片压缩失败'))),
      'image/webp',
      quality,
    );
  });
}

async function loadSource(file: File): Promise<ImageBitmap | HTMLImageElement> {
  if (typeof createImageBitmap === 'function') {
    try {
      return await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
      /* 旧浏览器不接受 orientation 参数 */
    }
    try {
      return await createImageBitmap(file);
    } catch {
      /* Safari / 特殊格式失败时回退到 <img> */
    }
  }
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new Error('无法解析这张图片'));
    };
    img.src = url;
  });
}
