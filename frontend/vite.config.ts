import { defineConfig, type Plugin } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'
import path from 'path'
import { readFileSync, writeFileSync } from 'fs'
import { PUBLIC_PAGES, withPageContent } from './src/publicPages'

// /llms-full.txt is llms.txt plus every public page's Markdown copy, assembled from public/ so it never drifts.
const LLMS_FULL_PARTS = ['llms.txt', 'index.html.md', 'install.md', 'terms.md']
const llmsFull = () =>
  LLMS_FULL_PARTS.map((f) => readFileSync(path.resolve(import.meta.dirname, 'public', f), 'utf8').trim()).join('\n\n---\n\n') + '\n'

const llmsFullPlugin = (): Plugin => ({
  name: 'opbx-llms-full',
  configureServer(server) {
    server.middlewares.use('/llms-full.txt', (_req, res) => {
      res.setHeader('Content-Type', 'text/plain; charset=utf-8')
      res.end(llmsFull())
    })
  },
  generateBundle() {
    this.emitFile({ type: 'asset', fileName: 'llms-full.txt', source: llmsFull() })
  },
})

// Each public page gets its own copy of index.html with its title, description, canonical address, Markdown link,
// structured data and a short summary, for crawlers that run no JavaScript. nginx serves these files (docker/nginx.conf).
const publicPageHeadsPlugin = (): Plugin => ({
  name: 'opbx-public-page-heads',
  // The dev server fills in the head per request.
  transformIndexHtml(html, { server, originalUrl }) {
    const page = server && PUBLIC_PAGES.find((p) => p.path === originalUrl?.split('?')[0])
    return page ? withPageContent(html, page) : html
  },
  writeBundle({ dir }) {
    const html = readFileSync(path.join(dir!, 'index.html'), 'utf8')
    for (const page of PUBLIC_PAGES) writeFileSync(path.join(dir!, page.htmlFile), withPageContent(html, page))
  },
})

// Parse allowed hosts from environment variable (comma-separated)
const parseAllowedHosts = (): string[] => {
  const defaultHosts = ['opbx_frontend', 'localhost', '.localhost']
  const envHosts = process.env.VITE_ALLOWED_HOSTS
  
  if (!envHosts) {
    return defaultHosts
  }
  
  // Split by comma and trim whitespace
  const customHosts = envHosts.split(',').map(host => host.trim()).filter(Boolean)
  
  // Merge with defaults, removing duplicates
  return [...new Set([...defaultHosts, ...customHosts])]
}

// https://vitejs.dev/config/
export default defineConfig({
  base: '/',
  plugins: [react(), tailwindcss(), llmsFullPlugin(), publicPageHeadsPlugin()],
  resolve: {
    alias: {
      '@': path.resolve(import.meta.dirname, './src'),
    },
  },
  server: {
    port: 3000,
    host: '0.0.0.0', // Required for Docker
    allowedHosts: parseAllowedHosts(),
    proxy: {
      '/api': {
        target: process.env.VITE_API_PROXY_TARGET || 'http://localhost:8000',
        changeOrigin: true,
        // Forward the browser's original Host/Proto so the backend can derive
        // public endpoint URLs (e.g. the API/MCP endpoint info box).
        xfwd: true,
      },
    },
  },
  build: {
    outDir: 'dist',
    sourcemap: true,
    rolldownOptions: {
      output: {
        codeSplitting: {
          groups: [
            { name: 'react-vendor', test: /node_modules[\\/](react|react-dom|react-router-dom)[\\/]/ },
            { name: 'query-vendor', test: /node_modules[\\/]@tanstack[\\/]react-query[\\/]/ },
            { name: 'ui-vendor', test: /node_modules[\\/]@radix-ui[\\/]react-(dialog|dropdown-menu|select)[\\/]/ },
          ],
        },
      },
    },
  },
})
