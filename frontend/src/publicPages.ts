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
};

export const PUBLIC_PAGES = [HOME_PAGE, INSTALL_PAGE];

/** index.html with its title and description replaced by the page's own head. */
export function withPageHead(html: string, page: PublicPage) {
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
  const result = html.replace(/<title>.*?<\/title>\s*<meta name="description"[^>]*>/s, () => head);
  if (result === html) throw new Error('index.html has no title and description to replace');
  return result;
}
