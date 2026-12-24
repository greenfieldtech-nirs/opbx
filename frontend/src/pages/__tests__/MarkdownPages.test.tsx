import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import type { ReactElement } from 'react';
import { render } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { APP_TITLE, HOME_PAGE, INSTALL_PAGE, PUBLIC_PAGES, SITE, withPageContent } from '@/publicPages';
import Home from '../Home';
import { faqs } from '../Home/FAQSection';
import { PLATFORMS } from '../Home/platformRingData';
import InstallGuide, { TRANSCRIPT, TROUBLE } from '../InstallGuide';
import { SECTIONS, TERMS_UPDATED } from '../TermsOfUse';

vi.mock('@/context/ConfigContext', () => ({ useConfig: () => ({ config: { front_page: 'home' }, isLoading: false }) }));

// The public/*.md files are hand-kept Markdown copies of these pages for AI agents (and llms-full.txt is
// built from them). Every piece of page content must appear in its copy, so editing a page without its
// .md fails here. The home and install pages are rendered and read whole, so a new section counts at once.
const root = path.resolve(import.meta.dirname, '../../..');
const read = (file: string) => readFileSync(path.join(root, file), 'utf8');
const norm = (s: string) => s.replace(/\s+/g, ' ').trim();
/** For rendered text: without Markdown marks and letter case. */
const plain = (s: string) => norm(s.replace(/\[([^\]]*)\]\([^)]*\)/g, '$1').replace(/[*`]/g, '')).toLowerCase();

function expectAllIn(file: string, texts: string[], as = norm) {
  const doc = as(read(`public/${file}`));
  expect(texts.filter((t) => !doc.includes(as(t))), `missing from public/${file}`).toEqual([]);
}

/** All text in <main>, with each drawing's description in place of its labels. Links are checked by address instead. */
function mainTexts(page: HTMLElement) {
  const main = page.querySelector('main')!;
  const drawings = [...main.querySelectorAll('svg[role="img"]')].map((svg) => svg.getAttribute('aria-label')!);
  main.querySelectorAll('svg, a, button, [role="group"], [aria-hidden="true"]').forEach((el) => el.remove());
  const texts: string[] = [];
  const walker = document.createTreeWalker(main, NodeFilter.SHOW_TEXT);
  while (walker.nextNode()) texts.push(norm(walker.currentNode.textContent ?? ''));
  // 'opbx — …' is the title bar of a drawn terminal window.
  return [...drawings, ...texts.filter((t) => /\w/.test(t) && !t.startsWith('opbx — '))];
}

/** Every address linked from `el`, without the jumps inside a page. */
const links = (el: Element) =>
  [...new Set([...el.querySelectorAll('a')].map((a) => a.getAttribute('href')!))].filter((href) => !/^\/?#/.test(href) && href !== '/');

const renderPage = (page: ReactElement) => render(<MemoryRouter>{page}</MemoryRouter>).container;

beforeEach(() => {
  vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => {}, removeEventListener: () => {} }));
  vi.stubGlobal('IntersectionObserver', class { observe() {} disconnect() {} });
  vi.stubGlobal('fetch', () => Promise.resolve({ ok: false }));
});

describe('Markdown copies of the public pages', () => {
  it('index.html.md has all text, drawings and links of the homepage', () => {
    const page = renderPage(<Home />);
    expectAllIn('index.html.md', links(page));
    // The answers of closed questions and the logos on the ring are not in the page's text.
    expectAllIn('index.html.md', [...mainTexts(page), ...faqs.flatMap((f) => [f.question, f.answer]), ...PLATFORMS], plain);
  });

  it('install.md has all text, commands and links of the install guide', () => {
    const page = renderPage(<InstallGuide />);
    expectAllIn('install.md', [...links(page.querySelector('main')!), TRANSCRIPT, ...TROUBLE.flatMap(({ code }) => code ?? [])]);
    expectAllIn('install.md', mainTexts(page), plain);
  });

  it('terms.md has every section of the Terms of Use, word for word', () => {
    expectAllIn('terms.md', [
      `Last updated ${TERMS_UPDATED}`,
      ...SECTIONS.flatMap((s, i) => [
        `${i + 1}. ${s.title}`,
        ...s.body.flatMap((b) => {
          if (typeof b === 'string') return [b];
          if ('lead' in b) return [b.lead, b.text];
          if ('list' in b) return b.list;
          return b.defs.flatMap(([term, meaning]) => [term, meaning]);
        }),
      ]),
    ]);
  });
});

describe('Heads of the public pages', () => {
  it.each(PUBLIC_PAGES)('$path has its own title, address, Markdown link and structured data', (page) => {
    const html = withPageContent(read('index.html'), page);
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const attr = (selector: string, name: string) => [...doc.querySelectorAll(selector)].map((el) => el.getAttribute(name));
    expect([...doc.querySelectorAll('title')].map((t) => t.textContent)).toEqual([page.title]);
    expect(attr('meta[name="description"]', 'content')).toEqual([page.description]);
    expect(attr('link[rel="canonical"]', 'href')).toEqual([SITE + page.path]);
    expect(attr('link[rel="alternate"][type="text/markdown"]', 'href')).toEqual([page.markdown]);
    expect(JSON.parse(doc.querySelector('script[type="application/ld+json"]')!.textContent!)).toEqual(page.jsonLd);
    // The summary without JavaScript says only what the Markdown copy says.
    const summary = doc.querySelector('noscript main')!;
    expect(summary.querySelectorAll('h1')).toHaveLength(1);
    summary.querySelectorAll('li:has(a)').forEach((li) => li.remove());
    const lines = [...summary.querySelectorAll('h1, p, li, pre')].flatMap((el) => el.textContent!.split('\n'));
    expectAllIn(page.markdown, lines, plain);
    expect(existsSync(path.join(root, 'public', page.markdown))).toBe(true);
    expect(read('public/llms.txt')).toContain(`](${page.markdown})`);
    // nginx must serve this page's file, not the app's index.html.
    expect(read('docker/nginx.conf')).toMatch(new RegExp(`location = ${page.path} \\{\\s*try_files /${page.htmlFile} `));
  });

  it('sets the page title in the browser, and the app title after leaving', () => {
    expect(read('index.html')).toContain(`<title>${APP_TITLE}</title>`);
    for (const [page, { title }] of [[<Home />, HOME_PAGE], [<InstallGuide />, INSTALL_PAGE]] as const) {
      const { unmount } = render(<MemoryRouter>{page}</MemoryRouter>);
      expect(document.title).toBe(title);
      unmount();
      expect(document.title).toBe(APP_TITLE);
    }
  });
});
