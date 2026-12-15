import { Link, useParams } from 'react-router-dom';
import { useEffect, useState } from 'react';
import Layout from '../layouts/LandingLayout';
import { Clock, ArrowLeft } from 'lucide-react';
import NotFound from './NotFound';
import { renderInlineLinks } from '../lib/inlineLinks.jsx';
import { formatBlogDate } from '../lib/format';
import { CITIES, COUNTRIES } from '../data/locationSeo.js';
import { inPlace } from '../data/placeGrammar.js';

// D-04 (2026-11-24 audit, Phase 8): the in-article "Continue reading"
// block — 2 related posts + one place link, spliced into the article
// flow after the 3rd block (or at the end for short posts), the exact
// position rule routes/blog-ssr.php applies to the served HTML. DB posts
// carry the block's data from the server (window.__SSR_POST__ or
// /api/ai/posts/:slug, both computed by the blog-ssr.php helpers); the 8
// static articles compute it here from the site's own data — related by
// category, and a place link only for a place the article itself names
// that has a city/country page (those routes are generated from
// CITIES/COUNTRIES, so the target exists by construction).
const PLACE_CANDIDATES = [
  ...CITIES.map((c) => ({ name: c.name, href: `/city/${c.slug}/` })),
  ...COUNTRIES.map((c) => ({ name: c.name, href: `/country/${c.slug}/` })),
].sort((a, b) => b.name.length - a.name.length);

function placeLinkFor(text) {
  for (const c of PLACE_CANDIDATES) {
    if (c.name.length < 4) continue;
    const re = new RegExp(`\\b${c.name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\b`, 'i');
    if (re.test(text)) return { href: c.href, label: `Shia matrimony ${inPlace(c.name)}` };
  }
  return null;
}

// articles.js holds all eight full-length articles — dynamically imported so
// it ships as its own async chunk instead of bloating the shared entry chunk.
const MONTHS = { Jan: '01', Feb: '02', Mar: '03', Apr: '04', May: '05', Jun: '06', Jul: '07', Aug: '08', Sep: '09', Oct: '10', Nov: '11', Dec: '12' };
function toISO(display) {
  const m = /^([A-Za-z]{3}) (\d{1,2}), (\d{4})$/.exec(display || '');
  return m ? `${m[3]}-${MONTHS[m[1]]}-${m[2].padStart(2, '0')}` : undefined;
}

// Individual article page: /blog/:slug — crawlable URL, unique meta (via Seo),
// and Article structured data for rich results.
export default function BlogPost() {
  const { slug } = useParams();
  const [articles, setArticles] = useState(null);
  // Server-rendered post payload (injected by routes/blog-ssr.php as
  // window.__SSR_POST__): the article HTML is already in the document, so
  // skip the API fetch and render immediately — no content flash.
  const [dbPost, setDbPost] = useState(() => {
    try {
      const w = typeof window !== 'undefined' ? window.__SSR_POST__ : null;
      return w && w.slug === slug ? w : null;
    } catch {
      return null;
    }
  });
  const [dbLoading, setDbLoading] = useState(false);
  const [coverFailed, setCoverFailed] = useState(false);
  useEffect(() => { setCoverFailed(false); }, [slug]);
  useEffect(() => {
    let on = true;
    import('../data/articles.js').then((m) => { if (on) setArticles(m.articles); });
    return () => { on = false; };
  }, []);
  const article = articles?.find((a) => a.slug === slug);

  // Only 404 after we've checked BOTH static articles and the database.
  // dbChecked tracks whether the DB lookup has completed (or was skipped
  // because a static article matched).
  const [dbChecked, setDbChecked] = useState(false);
  useEffect(() => {
    // Found in the static list — no DB lookup needed.
    if (article) { setDbChecked(true); return; }
    if (dbPost) {
      // Server-rendered payload for THIS slug — no fetch needed.
      if (dbPost.slug === slug) { setDbChecked(true); return; }
      // Stale payload from a previously viewed post (client-side nav) —
      // drop it and fall through to the fetch below.
      setDbPost(null);
      setDbChecked(false);
      return;
    }
    // Static list still loading — keep the skeleton. Setting dbChecked here
    // would flash the 404 page (and crawlers can snapshot it as a soft 404).
    if (!articles) return;
    setDbLoading(true);
    import('../lib/api/transport.js').then(({ http }) =>
      http.get(`/api/ai/posts/${encodeURIComponent(slug)}`)
        .then(r => setDbPost(r?.post || r || null))
        .catch(() => setDbPost(null))
        .finally(() => { setDbLoading(false); setDbChecked(true); })
    ).catch(() => {
      // Transport chunk failed to load — don't hang on the skeleton forever.
      setDbLoading(false); setDbChecked(true);
    });
  }, [articles, article, slug, dbPost]);

  // Normalize a DB post to the article shape the template expects.
  // Only the payload matching the current slug counts (a stale payload from
  // client-side navigation is cleared by the effect above).
  const ssrPost = dbPost && dbPost.slug === slug ? dbPost : null;
  const post = article || (ssrPost ? {
    slug: ssrPost.slug,
    title: ssrPost.title,
    excerpt: ssrPost.excerpt,
    category: ssrPost.category,
    image: ssrPost.image_url || '/og-cover.jpg',
    date: formatBlogDate(ssrPost.published_at || ssrPost.created_at),
    // Normalize "5 minread" / "5 min read" variants to "5 min" — the template
    // appends " read", so cards and posts never show a spacing typo.
    readTime: (() => { const m = String(ssrPost.read_time || '5 min').match(/(\d+)\s*min/i); return m ? `${m[1]} min` : '5 min'; })(),
    // DB body is [{t:'p'|'h2'|'ul'|'ol'|'quote', x:'...'}]; convert to the
    // static article blocks. List items arrive newline-separated in x.
    body: (Array.isArray(ssrPost.body) ? ssrPost.body : []).map(b => ({
      type: ['h2', 'ul', 'ol', 'quote'].includes(b.t) ? b.t : 'p',
      text: b.x,
    })),
  } : null);

  // The "Continue reading" data for whichever post shape rendered.
  let continueReading = null;
  if (article && articles) {
    const others = articles.filter((a) => a.slug !== article.slug);
    const posts = [
      ...others.filter((a) => a.category === article.category),
      ...others.filter((a) => a.category !== article.category),
    ].slice(0, 2).map((a) => ({ slug: a.slug, title: a.title }));
    const text = `${article.title} ${(article.body || []).map((b) => b.text || b.x || '').join(' ')}`;
    continueReading = { posts, place: placeLinkFor(text) };
  } else if (ssrPost) {
    continueReading = {
      posts: Array.isArray(ssrPost.related) ? ssrPost.related : [],
      place: ssrPost.place || null,
    };
  }

  useEffect(() => {
    if (!post) return;
    // The SSR document (routes/blog-ssr.php) already embeds this tag —
    // don't duplicate it when the SPA takes over.
    if (document.getElementById('article-jsonld')) return;
    const data = {
      '@context': 'https://schema.org',
      '@type': 'Article',
      headline: post.title,
      description: post.excerpt,
      image: `https://shiarishta.com${post.image}`,
      datePublished: toISO(post.date),
      dateModified: toISO(post.date),
      author: {
        '@type': 'Organization',
        name: 'Shia Rishta',
        url: 'https://shiarishta.com/',
      },
      publisher: {
        '@type': 'Organization',
        name: 'Shia Rishta',
        logo: { '@type': 'ImageObject', url: 'https://shiarishta.com/icon-512.png' },
      },
      mainEntityOfPage: `https://shiarishta.com/blog/${post.slug}`,
      inLanguage: 'en',
    };
    const el = document.createElement('script');
    el.type = 'application/ld+json';
    el.id = 'article-jsonld';
    el.textContent = JSON.stringify(data);
    document.head.appendChild(el);
    return () => document.getElementById('article-jsonld')?.remove();
  }, [post]);

  if (!articles || dbLoading || !dbChecked) {
    return (
      <Layout>
        <main className="max-w-3xl mx-auto px-4 sm:px-6 py-12">
          <div className="animate-pulse">
            <div className="h-8 rounded-xl mb-4" style={{ background: 'var(--color-surface)' }} />
            <div className="h-4 rounded-xl w-2/3 mb-8" style={{ background: 'var(--color-surface)' }} />
            <div className="h-64 rounded-2xl" style={{ background: 'var(--color-surface)' }} />
          </div>
        </main>
      </Layout>
    );
  }

  if (!post && dbChecked) return <NotFound />;
  if (!post) return null;

  return (
    <Layout>
      <main className="max-w-3xl mx-auto px-4 sm:px-6 py-8 sm:py-12">
        <Link to="/blog" className="button ghost btn-sm mb-6 inline-flex items-center gap-2">
          <ArrowLeft className="w-4 h-4" /> Back to articles
        </Link>
        <span className="text-[11px] font-bold px-2.5 py-0.5 rounded-full" style={{ color: 'var(--color-primary)', background: 'var(--color-primary-subtle)' }}>{post.category}</span>
        <h1 style={{ fontSize: 'clamp(1.75rem,4vw,2.75rem)', fontWeight: 700, color: 'var(--color-ink)', lineHeight: 1.2, margin: '0.75rem 0 1rem' }}>{post.title}</h1>
        <div className="flex items-center gap-4 mb-6" style={{ color: 'var(--color-ink-faint)', fontSize: '0.8125rem' }}>
          <span className="flex items-center gap-1"><Clock className="w-3 h-3" /> {post.readTime} read</span>
          <span>{post.date}</span>
        </div>
        {/* Cover only when there is a real image that loads: the old
            unconditional tall block read as a blank gap when the image
            was missing or failed. */}
        {post.image && !coverFailed && (
          <div className="rounded-2xl overflow-hidden mb-8">
            <img src={post.image} alt={post.title} className="w-full h-64 sm:h-80 object-cover" loading="eager" onError={() => setCoverFailed(true)} />
          </div>
        )}
        <div style={{ color: 'var(--color-ink-secondary)', lineHeight: 1.8, fontSize: '1rem' }}>
          {(() => {
            const blocks = post.body.map((b, i) => {
            const type = b.type || b.t;
            if (type === 'h2') {
              return <h2 key={i} style={{ fontSize: '1.25rem', fontWeight: 700, color: 'var(--color-ink)', margin: '2rem 0 0.75rem' }}>{b.x || b.text}</h2>;
            }
            if (type === 'ul' || type === 'ol') {
              const items = String(b.x || b.text || '').split('\n').map(s => s.trim()).filter(Boolean);
              const Tag = type === 'ol' ? 'ol' : 'ul';
              return <Tag key={i} style={{ margin: '0 0 1.25rem 1.25rem', lineHeight: 1.8 }}>{items.map((it, j) => <li key={j}>{renderInlineLinks(it)}</li>)}</Tag>;
            }
            if (type === 'quote') {
              return <blockquote key={i} style={{ borderLeft: '3px solid var(--color-gold)', paddingLeft: '1rem', margin: '0 0 1.25rem', fontStyle: 'italic', color: 'var(--color-ink)' }}>{renderInlineLinks(b.x || b.text)}</blockquote>;
            }
            return <p key={i} style={{ marginBottom: '1.25rem' }}>{renderInlineLinks(b.x || b.text)}</p>;
            });
            // D-04: splice the "Continue reading" block into the flow at
            // the same position the SSR renderer uses (after the 3rd
            // block; at the end when the post has 3 or fewer).
            if (continueReading && (continueReading.posts.length > 0 || continueReading.place)) {
              blocks.splice(blocks.length > 3 ? 3 : blocks.length, 0, (
                <aside key="continue-reading" aria-label="Continue reading" style={{ border: '1px solid var(--color-border)', borderRadius: '1rem', padding: '1rem 1.25rem', margin: '0 0 1.25rem', background: 'var(--color-surface)' }}>
                  <h2 style={{ fontSize: '1.05rem', fontWeight: 700, color: 'var(--color-ink)', margin: '0 0 0.5rem' }}>Continue reading</h2>
                  <ul style={{ margin: '0 0 0 1.25rem', lineHeight: 1.8 }}>
                    {continueReading.posts.map((p) => (
                      <li key={p.slug}><Link to={`/blog/${p.slug}`}>{p.title}</Link></li>
                    ))}
                    {continueReading.place && (
                      <li><Link to={continueReading.place.href}>{continueReading.place.label}</Link></li>
                    )}
                  </ul>
                </aside>
              ));
            }
            return blocks;
          })()}
        </div>
        <div className="mt-8 pt-6" style={{ borderTop: '1px solid var(--color-border)' }}>
          <Link to="/auth/register" className="button primary px-6 py-2.5 font-semibold">Start your journey — it&rsquo;s free</Link>
        </div>
      </main>
    </Layout>
  );
}
