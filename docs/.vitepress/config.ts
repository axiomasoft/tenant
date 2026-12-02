import { defineConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'

// Available at build time (Node) without pulling in @types/node.
declare const process: { env: Record<string, string | undefined> }

// GitHub Pages serves a project site under /<repo>/; VITEPRESS_BASE=/ serves a custom domain.
const base = process.env.VITEPRESS_BASE || '/tenant/'
const repo = 'https://github.com/axiomasoft/tenant'

const sidebar = [
  {
    text: 'Getting started',
    items: [
      { text: 'Introduction', link: '/getting-started/introduction' },
      { text: 'Installation', link: '/getting-started/installation' },
      { text: 'Quick start', link: '/getting-started/quick-start' },
    ],
  },
  {
    text: 'Concepts',
    items: [
      { text: 'Selections and contexts', link: '/concepts/contexts' },
      { text: 'Runtime and frames', link: '/concepts/runtime' },
      { text: 'Composition', link: '/concepts/composition' },
      { text: 'Laravel profiles', link: '/concepts/profiles' },
    ],
  },
  {
    text: 'Guides',
    items: [
      { text: 'Laravel host setup', link: '/guides/laravel' },
      { text: 'HTTP requests', link: '/guides/http' },
      { text: 'Queued jobs', link: '/guides/queues' },
      { text: 'Panels', link: '/guides/panels' },
      { text: 'PostgreSQL owner', link: '/guides/postgres' },
      { text: 'Writing participants', link: '/guides/participants' },
    ],
  },
  {
    text: 'Reference',
    items: [
      { text: 'Configuration', link: '/reference/configuration' },
      { text: 'Container bindings', link: '/reference/bindings' },
      { text: 'Errors', link: '/reference/errors' },
      { text: 'Context wire format', link: '/reference/wire-format' },
      { text: 'PostgreSQL catalog', link: '/reference/postgres-catalog' },
    ],
  },
  {
    text: 'Advanced',
    items: [
      { text: 'Failure handling', link: '/advanced/failure-handling' },
      { text: 'Recovery', link: '/advanced/recovery' },
      { text: 'Security', link: '/advanced/security' },
    ],
  },
  {
    text: 'Development',
    items: [
      { text: 'Overview', link: '/development/' },
      { text: 'Architecture', link: '/development/architecture' },
      { text: 'Processes', link: '/development/processes' },
      { text: 'Testing', link: '/development/testing' },
      { text: 'CI', link: '/development/ci' },
      { text: 'Proposals', link: '/development/proposals' },
    ],
  },
]

export default withMermaid(
  defineConfig({
    lang: 'en-US',
    title: 'Tenant',
    description: 'One isolation runtime for multi-tenant PHP and Laravel applications.',
    base,
    srcExclude: ['adr/**'],
    themeConfig: {
      siteTitle: 'Tenant',
      nav: [
        { text: 'Guide', link: '/getting-started/introduction', activeMatch: '/(getting-started|concepts|guides)/' },
        { text: 'Reference', link: '/reference/configuration', activeMatch: '/reference/' },
        { text: 'Development', link: '/development/', activeMatch: '/development/' },
      ],
      sidebar,
      socialLinks: [{ icon: 'github', link: repo }],
      footer: { message: 'Released under the MIT License.', copyright: 'Copyright © 2026-present Axioma Studio' },
      search: { provider: 'local' },
      editLink: { pattern: `${repo}/edit/main/docs/:path`, text: 'Edit this page on GitHub' },
    },
  }),
)
