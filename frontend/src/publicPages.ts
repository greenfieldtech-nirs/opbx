/** Head data of the public pages. vite.config.ts writes it into one HTML file per page, so it is there without JavaScript. */

/** The official site. Copies of these pages on self-hosted installs name it as their canonical address. */
export const SITE = 'https://opbx.cloudonix.cloud';
/** The title of every other route, from index.html. */
export const APP_TITLE = 'OPBX Admin - Business PBX Management';
const REPO = 'https://github.com/greenfieldtech-nirs/OPBX';

export type PublicPage = {
  path: string;
  /** The file nginx serves for this path (docker/nginx.conf). */
  htmlFile: string;
  markdown: string;
  title: string;
  description: string;
  /** schema.org data. Only facts the page itself states. */
  jsonLd: object;
  /** Short HTML summary for readers without JavaScript. Its wording comes from the Markdown copy. */
  summary: string;
};

const PUBLISHER = { '@type': 'Organization', name: 'OPBX Project', url: `${SITE}/`, sameAs: [REPO] };

export const HOME_PAGE: PublicPage = {
  path: '/',
  htmlFile: 'home.html',
  markdown: '/index.html.md',
  title: 'OPBX: Open-Source Business Phone System for AI and Humans',
  description:
    'OPBX is an open-source (MIT) business phone system and call center, built on Cloudonix, where AI voice agents and your team answer calls together.',
  jsonLd: {
    '@context': 'https://schema.org',
    '@graph': [
      { '@type': 'WebSite', name: 'OPBX', url: `${SITE}/`, inLanguage: 'en', publisher: PUBLISHER },
      {
        '@type': 'SoftwareApplication',
        name: 'OPBX',
        url: `${SITE}/`,
        description:
          'Open-source business PBX and call center built on the Cloudonix CPaaS, with AI voice agents, call routing, ring groups, call queues, IVR menus, business hours, an auto dialer, a browser web phone and an MCP server.',
        applicationCategory: 'BusinessApplication',
        operatingSystem: 'Linux, macOS (Docker or Podman)',
        license: `${REPO}/blob/main/LICENSE.md`,
        installUrl: `${SITE}/install`,
        softwareHelp: { '@type': 'CreativeWork', url: 'https://developers.cloudonix.com/opbx' },
        offers: {
          '@type': 'Offer',
          price: '0',
          priceCurrency: 'USD',
          description: 'The software is free under the MIT license. Cloudonix usage is billed separately.',
        },
        publisher: PUBLISHER,
      },
      {
        '@type': 'SoftwareSourceCode',
        name: 'OPBX',
        codeRepository: REPO,
        license: `${REPO}/blob/main/LICENSE.md`,
        programmingLanguage: ['PHP', 'TypeScript', 'Go', 'Java'],
      },
    ],
  },
  summary: `
      <h1>A Phone System Built For AI and Humans</h1>
      <p>Use Claude, Codex, or any other AI to build, deploy and manage your business phone system and call center. Built on Cloudonix.</p>
      <h2>What is OPBX?</h2>
      <p>OPBX is an open-source business PBX platform built on Cloudonix CPaaS.</p>
      <p>OPBX is the open-source phone system and call center where AI agents and your people work as one team.</p>
      <h2>Features</h2>
      <ul>
        <li>AI Voice Agents</li>
        <li>Auto Dialer</li>
        <li>AI Load Balancers</li>
        <li>Smart Call Routing</li>
        <li>Ring Groups</li>
        <li>IVR Menus</li>
        <li>Business Hours</li>
        <li>Real-Time Monitoring</li>
        <li>Call Recording</li>
        <li>Trunk Management</li>
        <li>Web Phone</li>
        <li>MCP Server for AI Agents</li>
        <li>Scoped API Keys</li>
        <li>Enterprise Security</li>
      </ul>
      <h2>Is OPBX really free?</h2>
      <p>OPBX is fully open source under the MIT license. You can self-host it on your own infrastructure at no cost. You will need a Cloudonix account for telephony services, which has its own pricing structure.</p>
      <h2>Read more</h2>
      <ul>
        <li><a href="/index.html.md">This page in full, as Markdown</a></li>
        <li><a href="/install">Install and upgrade guide</a></li>
        <li><a href="https://developers.cloudonix.com/opbx">OPBX documentation</a></li>
        <li><a href="${REPO}">Source code on GitHub</a></li>
        <li><a href="/terms.md">Terms of Use</a></li>
      </ul>`,
};

export const INSTALL_PAGE: PublicPage = {
  path: '/install',
  htmlFile: 'install.html',
  markdown: '/install.md',
  title: 'Install and Upgrade OPBX: Self-Hosted Open-Source PBX',
  description:
    'Install OPBX on a Linux server or a Mac with one guided command, ./install.sh. Requirements, start and stop, upgrades, settings and troubleshooting.',
  jsonLd: {
    '@context': 'https://schema.org',
    '@type': 'TechArticle',
    headline: 'Install and Upgrade OPBX',
    url: `${SITE}/install`,
    inLanguage: 'en',
    about: { '@type': 'SoftwareApplication', name: 'OPBX', url: `${SITE}/` },
    publisher: PUBLISHER,
  },
  summary: `
      <h1>Install &amp; Upgrade OPBX</h1>
      <p>One command installs OPBX: a guided installer asks a few questions, generates every secret, starts the stack and checks it. Upgrades are one command too.</p>
      <h2>Requirements</h2>
      <ul>
        <li>A Linux server or a Mac</li>
        <li>Docker 20.10+ with Compose 2.24.4+</li>
        <li>Git</li>
        <li>For production: a domain and your own HTTPS proxy</li>
        <li>A Cloudonix account</li>
      </ul>
      <h2>Install</h2>
      <pre>git clone https://github.com/greenfieldtech-nirs/opbx.git
cd opbx
./install.sh</pre>
      <h2>Read more</h2>
      <ul>
        <li><a href="/install.md">This page in full, as Markdown</a></li>
        <li><a href="/">What is OPBX?</a></li>
        <li><a href="https://developers.cloudonix.com/opbx">OPBX documentation</a></li>
        <li><a href="${REPO}">Source code on GitHub</a></li>
      </ul>`,
};

export const PUBLIC_PAGES = [HOME_PAGE, INSTALL_PAGE];

/** index.html with the page's own head, and its summary for readers without JavaScript. */
export function withPageContent(html: string, page: PublicPage) {
  const url = SITE + page.path;
  const head = [
    `<title>${page.title}</title>`,
    `<meta name="description" content="${page.description}" />`,
    `<link rel="canonical" href="${url}" />`,
    `<link rel="alternate" type="text/markdown" href="${page.markdown}" title="This page as Markdown" />`,
    `<link rel="describedby" type="text/plain" href="/llms.txt" />`,
    `<meta property="og:type" content="website" />`,
    `<meta property="og:site_name" content="OPBX" />`,
    `<meta property="og:title" content="${page.title}" />`,
    `<meta property="og:description" content="${page.description}" />`,
    `<meta property="og:url" content="${url}" />`,
    `<script type="application/ld+json">${JSON.stringify(page.jsonLd)}</script>`,
  ].join('\n    ');
  // The style undoes the site's CSS reset, which would flatten the headings, lists and links.
  const summary = `<noscript>
      <style>noscript main * { all: revert }</style>
      <main style="max-width: 45rem; margin: auto; padding: 2rem; line-height: 1.6">${page.summary}
      </main>
    </noscript>`;
  const oldHead = /<title>.*?<\/title>\s*<meta name="description"[^>]*>/s;
  const root = '<div id="root"></div>';
  if (!oldHead.test(html) || !html.includes(root)) throw new Error('index.html has no title and description, or no root element');
  return html.replace(oldHead, () => head).replace(root, () => `${root}\n    ${summary}`);
}
