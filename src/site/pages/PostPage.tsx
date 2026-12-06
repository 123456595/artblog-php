import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { api } from '../../shared/api';
import type { AttachmentItem, PostDetail } from '../../shared/types';
import { useApi, useActiveHeading, useDocumentMeta, useReadingProgress, useToc, formatDate } from '../lib/hooks';
import { useSite } from '../siteData';
import Header from '../components/Header';
import Footer from '../components/Footer';
import SmartImage from '../components/SmartImage';
import { Loading, TagLink } from '../components/ui';
import { ArrowRight, ArrowUpRight, ChevronLeft, ChevronRight, Copy, Share } from '../components/Icons';

interface ChallengeResponse {
  challengeId: string;
  image: string;
  expiresIn: number;
  method: string;
}

interface VerifyResponse {
  token: string;
  url: string;
  expiresIn: number;
  filename: string;
}

function attachmentLabel(ext: string): string {
  if (ext === 'docx') return 'WORD 文档';
  if (ext === 'xlsx') return 'EXCEL 表格';
  if (ext === 'pdf') return 'PDF 文档';
  return ext.toUpperCase();
}

export default function PostPage({ onSearch }: { onSearch: () => void }) {
  const { slug = '' } = useParams();
  const { data: post, error } = useApi<PostDetail>(`/posts/${slug}`);
  const { site } = useSite();
  const toc = useToc(post?.html ?? '');
  const active = useActiveHeading(toc);
  const progress = useReadingProgress();
  const [copied, setCopied] = useState(false);
  const [attTarget, setAttTarget] = useState<AttachmentItem | null>(null);
  const [challenge, setChallenge] = useState<ChallengeResponse | null>(null);
  const [attAnswer, setAttAnswer] = useState('');
  const [attLoading, setAttLoading] = useState(false);
  const [attBusy, setAttBusy] = useState(false);
  const [attError, setAttError] = useState('');

  useDocumentMeta(
    post ? `${post.title} — ${site?.meta.name ?? 'CodeKpy'}` : '正在加载 — CodeKpy',
    post?.seoDesc ?? post?.excerpt ?? undefined,
  );

  const loadChallenge = async (attachmentId: number) => {
    setAttLoading(true);
    setAttError('');
    setChallenge(null);
    try {
      const res = await api.get<ChallengeResponse>(`/attachments/${attachmentId}/challenge`);
      setChallenge(res);
    } catch (err) {
      setAttError(err instanceof Error ? err.message : '验证码加载失败');
    } finally {
      setAttLoading(false);
    }
  };

  const openAttachment = (att: AttachmentItem) => {
    setAttTarget(att);
    setAttAnswer('');
    void loadChallenge(att.id);
  };

  const closeAttachment = () => {
    if (attBusy) return;
    setAttTarget(null);
    setChallenge(null);
    setAttError('');
    setAttAnswer('');
  };

  const verifyAndDownload = async () => {
    if (!attTarget || !challenge || attBusy) return;
    setAttBusy(true);
    setAttError('');
    try {
      const res = await api.post<VerifyResponse>(`/attachments/${attTarget.id}/verify`, {
        challengeId: challenge.challengeId,
        answer: attAnswer.trim(),
      });
      setAttTarget(null);
      setChallenge(null);
      setAttAnswer('');
      window.location.assign(res.url);
    } catch (err) {
      setAttError(err instanceof Error ? err.message : '验证失败');
      setAttAnswer('');
      void loadChallenge(attTarget.id);
    } finally {
      setAttBusy(false);
    }
  };

  if (error) {
    return (
      <div className="page" id="main" tabIndex={-1}>
        <Header onSearch={onSearch} />
        <div className="shell">
          <div className="page-state">
            <span className="mono">文章不存在 / 404 · {error}</span>
            <Link className="link-arrow" to="/writing">
              返回文章列表 <ArrowRight />
            </Link>
          </div>
        </div>
        <Footer />
      </div>
    );
  }

  if (!post) {
    return (
      <div className="page" id="main" tabIndex={-1}>
        <Header onSearch={onSearch} />
        <Loading label="正在读取文章 / LOADING ENTRY" />
        <Footer />
      </div>
    );
  }

  const url = window.location.href;
  const shareText = post.title;

  const copyLink = () => {
    navigator.clipboard
      ?.writeText(url)
      .then(() => {
        setCopied(true);
        window.setTimeout(() => setCopied(false), 2000);
      })
      .catch(() => setCopied(false));
  };

  return (
    <div className="page" id="main" tabIndex={-1}>
      <Header onSearch={onSearch} />
      <div className="read-progress" aria-hidden="true">
        <i style={{ ['--p' as string]: progress }} />
      </div>

      <div className="shell">
        <div className="article-wrap">
          <header className="article-head">
            <div className="article-crumb mono">
              <Link to="/writing">WRITING</Link>
              <span>/</span>
              {post.tags[0] ? (
                <Link to={`/tag/${post.tags[0].slug}`}>{post.tags[0].name}</Link>
              ) : (
                <span>ENTRY</span>
              )}
              <span>/</span>
              <span>{formatDate(post.publishedAt)}</span>
            </div>
            <h1 className="article-title">{post.title}</h1>
            {post.subtitle && <p className="article-subtitle">{post.subtitle}</p>}
            <div className="article-meta mono">
              <span>BY {site?.meta.name ?? 'CodeKpy'}</span>
              <span className="sep">|</span>
              <time dateTime={post.publishedAt ?? ''}>{formatDate(post.publishedAt)}</time>
              <span className="sep">|</span>
              <span>READ {post.readingTime} MIN</span>
              {post.tags.length > 0 && <span className="sep">|</span>}
              {post.tags.slice(0, 3).map((t) => (
                <Link key={t.slug} to={`/tag/${t.slug}`}>
                  #{t.name}
                </Link>
              ))}
            </div>
            {post.cover && (
              <div className="article-cover">
                <SmartImage src={post.cover} preview={post.coverPreview} alt={post.title} />
              </div>
            )}
          </header>

          <div className="article-layout">
            <aside className="toc">
              <div className="toc-label">
                <span>目录 / TOC</span>
                <span>{String(toc.length).padStart(2, '0')}</span>
              </div>
              {toc.length > 0 ? (
                <ul>
                  {toc.map((item) => (
                    <li key={item.id}>
                      <a
                        className={`toc-link${item.level === 3 ? ' lv3' : ''}${
                          active === item.id ? ' is-active' : ''
                        }`}
                        href={`#${item.id}`}
                      >
                        {item.text}
                      </a>
                    </li>
                  ))}
                </ul>
              ) : (
                <span className="mono" style={{ color: 'var(--muted)' }}>
                  NO OUTLINE
                </span>
              )}
            </aside>

            <main className="article-main">
              <div className="md" dangerouslySetInnerHTML={{ __html: post.html }} />

              {post.attachments.length > 0 && (
                <section className="article-attachments" id="attachments">
                  <div className="att-head mono">
                    <span>ATTACHMENTS / 附件</span>
                    <span>{String(post.attachments.length).padStart(2, '0')} FILES</span>
                  </div>
                  <div className="attachment-list">
                    {post.attachments.map((att) => (
                      <div className="attachment-row" key={att.id}>
                        <span className="att-type">{att.ext.toUpperCase()}</span>
                        <div className="attachment-body">
                          <div className="attachment-name">{att.filename}</div>
                          <div className="attachment-meta mono">
                            {attachmentLabel(att.ext)} · {att.sizeText}
                          </div>
                        </div>
                        <button className="btn btn-ghost btn-sm" onClick={() => openAttachment(att)}>
                          下载
                          <span aria-hidden="true">↓</span>
                        </button>
                      </div>
                    ))}
                  </div>
                  <div className="attachment-note mono">
                    下载需通过人机验证 · 一次性链接 2 分钟内有效
                  </div>
                </section>
              )}

              <div className="article-foot">
                <div className="article-tags">
                  {post.tags.map((t) => (
                    <TagLink tag={t} key={t.slug} />
                  ))}
                </div>

                <div className="author-card">
                  {site?.meta.avatar && <img src={site.meta.avatar} alt={site.meta.name} />}
                  <div>
                    <div className="ac-name">{site?.meta.name ?? 'CodeKpy'}</div>
                    <div className="ac-bio">{site?.meta.intro ?? '一个探索 AI 的学生。'}</div>
                  </div>
                  <Link className="btn btn-ghost" to="/about">
                    关于作者 <ArrowUpRight />
                  </Link>
                </div>

                <nav className="post-nav" aria-label="上一篇下一篇">
                  {post.prev ? (
                    <Link to={`/writing/${post.prev.slug}`} className="prev">
                      <span className="pn-label">
                        <ChevronLeft /> PREV / 上一篇
                      </span>
                      <span className="pn-title">{post.prev.title}</span>
                    </Link>
                  ) : (
                    <div className="pn-empty">NO PREVIOUS ENTRY</div>
                  )}
                  {post.next ? (
                    <Link to={`/writing/${post.next.slug}`} className="next">
                      <span className="pn-label">
                        NEXT / 下一篇 <ChevronRight />
                      </span>
                      <span className="pn-title">{post.next.title}</span>
                    </Link>
                  ) : (
                    <div className="pn-empty">NO LATER ENTRY</div>
                  )}
                </nav>
              </div>
            </main>

            <aside className="article-side">
              <span className="mono">SHARE / 分享</span>
              <div className="side-share">
                <button onClick={copyLink}>
                  {copied ? '已复制' : '复制链接'} <Copy />
                </button>
                <a
                  href={`https://twitter.com/intent/tweet?url=${encodeURIComponent(url)}&text=${encodeURIComponent(shareText)}`}
                  target="_blank"
                  rel="noreferrer noopener"
                >
                  X / TWITTER <Share />
                </a>
                <a
                  href={`https://service.weibo.com/share/share.php?url=${encodeURIComponent(url)}&title=${encodeURIComponent(shareText)}`}
                  target="_blank"
                  rel="noreferrer noopener"
                >
                  微博 <Share />
                </a>
              </div>
              <span className="mono" style={{ marginTop: 10 }}>
                {progress >= 1 ? 'END OF ENTRY' : `${Math.round(progress * 100)}% READ`}
              </span>
            </aside>
          </div>

          {post.related.length > 0 && (
            <section className="related">
              <div className="sec-head">
                <span className="sec-ix">
                  <b>REL</b>
                  <span>/</span>
                  相关文章 RELATED
                </span>
                <span className="sec-meta">{post.related.length} ENTRIES</span>
              </div>
              <div className="related-grid">
                {post.related.map((r, i) => (
                  <Link className="related-card" to={`/writing/${r.slug}`} key={r.slug}>
                    <span className="rc-ix">REL.{String(i + 1).padStart(2, '0')}</span>
                    <span className="rc-title">{r.title}</span>
                    <span className="rc-meta">
                      {formatDate(r.publishedAt)} · {r.readingTime} MIN
                    </span>
                  </Link>
                ))}
              </div>
            </section>
          )}
        </div>
      </div>

      {attTarget && (
        <div
          className="att-modal-mask"
          onMouseDown={(e) => {
            if (e.target === e.currentTarget) closeAttachment();
          }}
        >
          <div className="att-modal" role="dialog" aria-modal="true" aria-label="附件下载验证">
            <div className="att-modal-head">
              <span className="mono">DOWNLOAD VERIFY / 下载验证</span>
              <button className="att-close" onClick={closeAttachment} aria-label="关闭">
                ×
              </button>
            </div>
            <div className="att-modal-body">
              <div className="att-file-line">
                <span className="att-type">{attTarget.ext.toUpperCase()}</span>
                <div>
                  <div className="attachment-name">{attTarget.filename}</div>
                  <div className="attachment-meta mono">
                    {attachmentLabel(attTarget.ext)} · {attTarget.sizeText}
                  </div>
                </div>
              </div>

              {attError && <div className="att-error">{attError}</div>}

              {attLoading ? (
                <div className="att-loading mono">正在生成验证码…</div>
              ) : challenge ? (
                <>
                  <img
                    className="att-captcha"
                    src={challenge.image}
                    alt="图片验证码"
                    onClick={() => attTarget && void loadChallenge(attTarget.id)}
                  />
                  <div className="att-captcha-row">
                    <input
                      className="att-input"
                      value={attAnswer}
                      maxLength={8}
                      placeholder="输入图中字符"
                      onChange={(e) => setAttAnswer(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter') void verifyAndDownload();
                      }}
                    />
                    <button
                      className="att-refresh"
                      onClick={() => void loadChallenge(attTarget.id)}
                      disabled={attBusy}
                    >
                      换一张
                    </button>
                  </div>
                  <div className="att-hint mono">点击图片可刷新 · 不区分大小写 · 令牌 2 分钟内有效</div>
                </>
              ) : (
                <button className="att-refresh" onClick={() => void loadChallenge(attTarget.id)}>
                  重新获取验证码
                </button>
              )}

              <div className="att-actions">
                <button className="btn btn-ghost btn-sm" onClick={closeAttachment} disabled={attBusy}>
                  取消
                </button>
                <button
                  className="btn btn-primary btn-sm"
                  onClick={() => void verifyAndDownload()}
                  disabled={!challenge || attAnswer.trim() === '' || attBusy}
                >
                  {attBusy ? '验证中…' : '验证并下载'}
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      <Footer />
    </div>
  );
}
