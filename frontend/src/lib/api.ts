import axios, { AxiosError } from 'axios';
import { toast } from 'sonner';
import { useSession } from '@/store/session';
import { API_ROOT, appUrl } from '@/lib/base';

export type Paged<T> = { data: T[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };

export class ApiError extends Error {
  status: number;
  code?: string;
  errors?: Record<string, string[]>;
  constructor(message: string, status: number, code?: string, errors?: Record<string, string[]>) {
    super(message);
    this.status = status;
    this.code = code;
    this.errors = errors;
  }
}

export const http = axios.create({
  baseURL: `${API_ROOT}/api/v1`,
  withCredentials: true,
  withXSRFToken: true,
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  timeout: 30000,
});

http.interceptors.request.use((cfg) => {
  const { locationId, supportSessionId } = useSession.getState();
  if (locationId) cfg.headers['X-Location-Id'] = String(locationId);
  if (supportSessionId) cfg.headers['X-Support-Session'] = String(supportSessionId);
  return cfg;
});

http.interceptors.response.use(
  (r) => r,
  (err: AxiosError<{ message?: string; code?: string; errors?: Record<string, string[]> }>) => {
    const status = err.response?.status ?? 0;
    const body = err.response?.data;
    const message = body?.message || (status === 0 ? 'Network error – check your connection.' : 'Request failed.');
    if (status === 401) {
      useSession.getState().reset();
      if (!location.pathname.startsWith(appUrl('/login'))) location.href = appUrl('/login');
    }
    if (status === 419) {
      toast.error('Session expired. Please sign in again.');
      useSession.getState().reset();
      location.href = appUrl('/login');
    }
    return Promise.reject(new ApiError(message, status, body?.code, body?.errors));
  },
);

export const csrf = () => axios.get(`${API_ROOT}/sanctum/csrf-cookie`, { withCredentials: true });

export const newIdemKey = () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`);

export async function get<T>(url: string, params?: Record<string, unknown>): Promise<T> {
  const { data } = await http.get(url, { params: clean(params) });
  return data;
}
export async function post<T>(url: string, body?: unknown, idem?: string): Promise<T> {
  const { data } = await http.post(url, body, idem ? { headers: { 'Idempotency-Key': idem } } : undefined);
  return data;
}
export async function put<T>(url: string, body?: unknown): Promise<T> {
  const { data } = await http.put(url, body);
  return data;
}
export async function del<T>(url: string): Promise<T> {
  const { data } = await http.delete(url);
  return data;
}

export async function download(url: string, params?: Record<string, unknown>, fallbackName = 'download') {
  const res = await http.get(url, { params: clean(params), responseType: 'blob' });
  const cd = res.headers['content-disposition'] as string | undefined;
  const name = cd?.match(/filename="?([^"]+)"?/)?.[1] ?? fallbackName;
  const href = URL.createObjectURL(res.data);
  const a = document.createElement('a');
  a.href = href;
  a.download = name;
  a.click();
  setTimeout(() => URL.revokeObjectURL(href), 2000);
}

function clean(p?: Record<string, unknown>) {
  if (!p) return undefined;
  const o: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(p)) if (v !== undefined && v !== null && v !== '') o[k] = v;
  return o;
}

export function errMsg(e: unknown): string {
  return e instanceof Error ? e.message : 'Something went wrong';
}
