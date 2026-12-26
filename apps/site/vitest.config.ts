/// <reference types="vitest/config" />
// Astro's Vite setup lets a test render a real .astro component (the Astro
// container API), so the CSP tests check what a page actually carries.
import { getViteConfig } from 'astro/config';

// The first test that renders a page compiles it as well. On a busy computer
// that takes longer than the default five seconds.
export default getViteConfig({ test: { testTimeout: 30_000 } });
