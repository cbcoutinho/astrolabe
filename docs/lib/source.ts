import { loader } from "fumadocs-core/source";
import { lucideIconsPlugin } from "fumadocs-core/source/lucide-icons";
import { defineDocs } from "fumadocs-mdx/macro";
import { docsRoute } from "./shared";

// Compiled at build time by the fumadocs-mdx bundler plugin (createMDX in
// next.config.mjs). Sync so pages can read `page.data.body` directly.
const docs = defineDocs({
  dir: "content/docs",
  docs: { async: false },
});

// See https://fumadocs.dev/docs/headless/source-api for more info
export const source = loader({
  baseUrl: docsRoute,
  source: docs.toFumadocsSource(),
  plugins: [lucideIconsPlugin()],
});
