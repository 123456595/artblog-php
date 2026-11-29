import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '../../shared/api';
import type { PluginRecord } from '../types';
import { ConfirmModal, Empty, Icon, Loading, Modal, Notice } from './ui';

const PERMISSION_LABELS: Record<string, string> = {
  'admin.route': '注册后台页面',
  'public.route': '注册公开站点页面',
  'db.read': '读取数据库（仅 SELECT）',
  'db.write': '写入数据库（INSERT / UPDATE / DELETE）',
  'http.outbound': '发起外部 HTTP 请求',
  'files.read': '读取插件包内文件',
};

const STATUS_TEXT: Record<PluginRecord['status'], string> = {
  pending: '待审核',
  enabled: '已启用',
  disabled: '已停用',
};

function statusClass(status: PluginRecord['status']): string {
  if (status === 'enabled') return 'badge badge-ok';
  if (status === 'pending') return 'badge badge-warn';
  return 'badge';
}

export default function PluginManager() {
  const [rows, setRows] = useState<PluginRecord[] | null>(null);
  const [error, setError] = useState('');
  const [tip, setTip] = useState('');
  const [busy, setBusy] = useState(false);
  const [review, setReview] = useState<PluginRecord | null>(null);
  const [agree, setAgree] = useState(false);
  const [removing, setRemoving] = useState<PluginRecord | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      const res = await api.get<{ plugins: PluginRecord[] }>('/admin/plugins');
      setRows(res.plugins);
    } catch (err) {
      setError(err instanceof Error ? err.message : '插件列表加载失败');
      setRows([]);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const onFile = async (file: File | undefined) => {
    if (!file || busy) return;
    setBusy(true);
    setError('');
    setTip('');
    try {
      const row = await api.uploadPlugin<PluginRecord>(file);
      setTip(`已上传「${row.name}」，静态审计通过，等待审核启用。`);
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : '插件上传失败');
    } finally {
      setBusy(false);
    }
  };

  const openReview = (row: PluginRecord) => {
    setReview(row);
    setAgree(false);
    setError('');
    setTip('');
  };

  const closeReview = () => {
    setReview(null);
    setAgree(false);
  };

  const enable = async () => {
    if (!review || !agree || busy) return;
    setBusy(true);
    setError('');
    setTip('');
    try {
      await api.post(`/admin/plugins/${review.id}/enable`, {
        confirm: true,
        permissions: review.permissions,
      });
      setTip(`「${review.name}」已启用。`);
      closeReview();
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : '启用失败');
    } finally {
      setBusy(false);
    }
  };

  const disable = async (row: PluginRecord) => {
    if (busy) return;
    setBusy(true);
    setError('');
    setTip('');
    try {
      await api.post(`/admin/plugins/${row.id}/disable`);
      setTip(`「${row.name}」已停用。`);
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : '停用失败');
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!removing || busy) return;
    setBusy(true);
    setError('');
    setTip('');
    try {
      await api.del(`/admin/plugins/${removing.id}`);
      setTip(`「${removing.name}」已删除。`);
      setRemoving(null);
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : '删除失败');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="panel">
      <div className="panel-head">
        <div className="panel-title">
          <b>PLUGINS</b>插件系统
        </div>
        <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
          <input
            ref={fileRef}
            type="file"
            accept=".zip"
            style={{ display: 'none' }}
            onChange={(e) => {
              const file = e.target.files?.[0];
              e.target.value = '';
              void onFile(file);
            }}
          />
          <button
            className="btn btn-primary btn-sm"
            onClick={() => fileRef.current?.click()}
            disabled={busy}
          >
            <Icon name="upload" size={12} />
            {busy ? '处理中…' : '上传插件包'}
          </button>
        </div>
      </div>

      {(error || tip) && (
        <div className="panel-body" style={{ borderBottom: '1px solid var(--line)', paddingBottom: 12 }}>
          {error ? <Notice kind="err">{error}</Notice> : <Notice kind="ok">{tip}</Notice>}
        </div>
      )}

      <div className="panel-body" style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
        <div className="field-hint">
          上传 ZIP 包后进入待审核状态；只有在此手动同意权限后插件才会启用。禁用的 PHP 函数、动态调用、反射与直接
          SQL / 文件操作会在上传时被静态审计拦截。
        </div>

        {rows === null ? (
          <Loading text="LOADING PLUGINS" />
        ) : rows.length === 0 ? (
          <Empty text="还没有插件，上传一个 ZIP 包开始" />
        ) : (
          rows.map((row) => (
            <div
              key={row.id}
              style={{
                border: '1px solid var(--line)',
                borderRadius: 'var(--radius)',
                padding: '12px 14px',
                display: 'flex',
                flexDirection: 'column',
                gap: 8,
              }}
            >
              <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
                <b style={{ fontSize: 13 }}>{row.name}</b>
                <span
                  style={{
                    fontFamily: 'var(--font-mono)',
                    fontSize: 10,
                    color: 'var(--muted)',
                    letterSpacing: '0.08em',
                  }}
                >
                  {row.slug} · v{row.version}
                </span>
                <span className={statusClass(row.status)}>{STATUS_TEXT[row.status]}</span>
                <span style={{ flex: 1 }} />
                {row.status === 'enabled' ? (
                  <button className="btn btn-ghost btn-sm" onClick={() => void disable(row)} disabled={busy}>
                    停用
                  </button>
                ) : (
                  <button className="btn btn-primary btn-sm" onClick={() => openReview(row)} disabled={busy}>
                    {row.status === 'pending' ? '审核并启用' : '重新启用'}
                  </button>
                )}
                <button className="icon-btn" title="删除" onClick={() => setRemoving(row)} disabled={busy}>
                  <Icon name="trash" />
                </button>
              </div>

              {row.description ? (
                <div style={{ fontSize: 12, color: 'var(--muted)', lineHeight: 1.6 }}>{row.description}</div>
              ) : null}

              <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                {row.permissions.length === 0 ? (
                  <span className="field-hint">未声明任何权限</span>
                ) : (
                  row.permissions.map((permission) => (
                    <span className="badge" key={permission}>
                      {permission}
                    </span>
                  ))
                )}
              </div>

              {row.pages.length > 0 ? (
                <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', fontSize: 11 }}>
                  {row.pages.map((page) => (
                    <span key={`${page.type}:${page.slug}`}>
                      {row.status === 'enabled' ? (
                        <a
                          className="link-arrow"
                          href={page.url}
                          target={page.type === 'public' ? '_blank' : undefined}
                          rel="noreferrer"
                        >
                          {page.type === 'admin' ? '后台' : '公开'} · {page.title}
                        </a>
                      ) : (
                        <span style={{ color: 'var(--muted)' }}>
                          {page.type === 'admin' ? '后台' : '公开'} · {page.title}
                        </span>
                      )}
                    </span>
                  ))}
                </div>
              ) : null}

              {row.reason ? <div className="field-hint">原因：{row.reason}</div> : null}
            </div>
          ))
        )}
      </div>

      {review && (
        <Modal
          title={`审核插件 · ${review.name}`}
          onClose={closeReview}
          footer={
            <>
              <button className="btn btn-ghost btn-sm" onClick={closeReview} disabled={busy}>
                取消
              </button>
              <button className="btn btn-primary btn-sm" onClick={() => void enable()} disabled={busy || !agree}>
                {busy ? '启用中…' : '同意并启用'}
              </button>
            </>
          }
        >
          <div style={{ display: 'flex', flexDirection: 'column', gap: 14, fontSize: 13, lineHeight: 1.7 }}>
            <div>
              <b>{review.name}</b> <span className="num">{review.slug} · v{review.version}</span>
              {review.description ? <p style={{ color: 'var(--muted)', marginTop: 6 }}>{review.description}</p> : null}
            </div>

            <div>
              <div className="field-label" style={{ marginBottom: 6 }}>
                <span>插件声明的权限</span>
              </div>
              {review.permissions.length === 0 ? (
                <div className="field-hint">该插件未声明任何权限，只能输出静态页面。</div>
              ) : (
                <table className="tbl">
                  <tbody>
                    {review.permissions.map((permission) => (
                      <tr key={permission}>
                        <td style={{ width: 170 }}>
                          <code>{permission}</code>
                        </td>
                        <td>{PERMISSION_LABELS[permission] ?? '未知权限'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>

            <div>
              <div className="field-label" style={{ marginBottom: 6 }}>
                <span>提供的页面</span>
              </div>
              <ul style={{ margin: 0, paddingLeft: 18 }}>
                {review.pages.map((page) => (
                  <li key={`${page.type}:${page.slug}`}>
                    {page.type === 'admin' ? '后台页面' : '公开页面'}：{page.title}
                    <code style={{ marginLeft: 8 }}>{page.url}</code>
                  </li>
                ))}
              </ul>
            </div>

            <label style={{ display: 'flex', alignItems: 'flex-start', gap: 8 }}>
              <input
                type="checkbox"
                checked={agree}
                onChange={(e) => setAgree(e.target.checked)}
                style={{ marginTop: 4 }}
              />
              <span>我已阅读上述权限，理解插件代码将以主进程 include 方式运行，并同意启用该插件。</span>
            </label>
          </div>
        </Modal>
      )}

      {removing && (
        <ConfirmModal
          title="删除插件"
          text={`确认删除「${removing.name}」？插件目录与数据库记录都会移除，且不可恢复。`}
          onCancel={() => setRemoving(null)}
          onConfirm={() => void remove()}
          busy={busy}
        />
      )}
    </div>
  );
}
