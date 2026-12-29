/// <reference types="astro/client" />

// What `tsc` does not know by itself, for `npm run typecheck`. It reads the .ts
// files of the site and their tests, never what is inside an .astro file.
declare module '*.astro' {
  const component: import('astro/runtime/server/index.js').AstroComponentFactory;
  export default component;
  /** Only a page with a parameter in its name has it. */
  export function getStaticPaths(): { params: Record<string, string> }[];
}

// jsdom has no types of its own.
declare module 'jsdom';
