import { useQuery } from '@tanstack/react-query';
import { useEffect } from 'react';
import { get } from './api';
import { useSession } from '@/store/session';

export type Metal = { id: number; code: string; name: string; is_active: boolean };
export type Purity = { id: number; metal_id: number; label: string; karat: string | null; fineness: string; conversion_factor: string; is_reference: boolean; is_active: boolean; sort: number };
export type Category = { id: number; metal_id: number; parent_id: number | null; name: string; code: string | null; default_hsn: string; is_active: boolean };
export type TaxRate = { id: number; name: string; hsn_code: string; rate: string; applies_to: string; is_default: boolean; is_active: boolean };
export type Masters = { metals: Metal[]; purities: Purity[]; categories: Category[]; tax_rates: TaxRate[] };
export type RateInfo = { metal_rate_id: number; rate_per_gram: string; rate_per_10g: string; rate_per_kg: string; source: string; scope: string; derived_from: string | null; effective_from: string; is_current: boolean };
export type CurrentRate = { purity_id: number; metal_id: number; metal_code: string; metal: string; label: string; karat: string | null; fineness: string; is_reference: boolean; sell: RateInfo | null; buy: RateInfo | null };

export function useMasters() {
  const loc = useSession((s) => s.locationId);
  return useQuery({ queryKey: ['masters', loc], queryFn: () => get<{ data: Masters }>('/masters').then((r) => r.data), staleTime: 5 * 60_000 });
}

export function useRates() {
  const loc = useSession((s) => s.locationId);
  return useQuery({ queryKey: ['rates', loc], queryFn: () => get<{ data: CurrentRate[] }>('/metal-rates/current').then((r) => r.data), staleTime: 60_000, refetchInterval: 120_000 });
}

export function useApprovalCounts() {
  const loc = useSession((s) => s.locationId);
  const me = useSession((s) => s.me);
  return useQuery({
    queryKey: ['approval-counts', loc],
    queryFn: () => get<{ data: { inbox: number; ready_to_use: number; unread_notifications: number } }>('/approvals/counts').then((r) => r.data),
    refetchInterval: 20_000,
    enabled: !!me?.tenant,
  });
}

/** Global keyboard shortcut. */
export function useHotkey(key: string, fn: (e: KeyboardEvent) => void, deps: unknown[] = []) {
  useEffect(() => {
    const h = (e: KeyboardEvent) => {
      const k = [e.ctrlKey || e.metaKey ? 'mod+' : '', e.altKey ? 'alt+' : '', e.key.toLowerCase()].join('');
      if (k === key.toLowerCase()) fn(e);
    };
    window.addEventListener('keydown', h);
    return () => window.removeEventListener('keydown', h);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps);
}

export const purityRate = (rates: CurrentRate[] | undefined, purityId?: number | null, type: 'sell' | 'buy' = 'sell') =>
  rates?.find((r) => r.purity_id === purityId)?.[type] ?? null;
