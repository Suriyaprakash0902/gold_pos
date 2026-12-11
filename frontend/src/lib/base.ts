// App base path without a trailing slash, e.g. "/gold_pos" (from Vite's `base`; "" when served at the root).
export const BASE = import.meta.env.BASE_URL.replace(/\/+$/, '');

/** Prefix an absolute app path ("/sales/1/print") with the base path. */
export const appUrl = (path: string) => `${BASE}${path.startsWith('/') ? path : `/${path}`}`;

/**
 * Laravel backend root (the folder that holds public/index.php), without a trailing slash.
 * Set VITE_API_URL in frontend/.env, e.g. https://360degweb.in/gold_pos/backend/public.
 * Empty → same origin under the app base path (/gold_pos/api/..., proxied by Vite in development).
 */
export const API_ROOT = ((import.meta.env.VITE_API_URL as string | undefined) ?? '').trim().replace(/\/+$/, '') || BASE;
