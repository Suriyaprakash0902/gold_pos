import { create } from 'zustand';
import { persist } from 'zustand/middleware';

export type Location = { id: number; name: string; code: string; city?: string; state_code?: string; gstin?: string; invoice_prefix?: string; address?: string; phone?: string; theme_color?: string | null };
export type Me = {
  user: { id: number; name: string; email: string; is_super_admin: boolean; mfa_enabled: boolean };
  tenant?: { id: number; name: string; code: string; legal_name?: string; gstin?: string; logo_path?: string; address?: string; phone?: string; settings: Settings };
  subscription?: { plan: string; ends_on: string; status: string; grace_days: number } | null;
  locations?: Location[];
  current_location_id?: number | null;
  permissions?: string[];
  limits?: { max_discount_percent: string; max_rate_override_percent: string };
  support_session?: number | null;
  read_only?: boolean;
};
export type Settings = {
  rounding_step: string;
  tax_inclusive: boolean;
  require_daily_rate?: boolean;
  require_exchange_approval_above: string;
  invoice: { template: 'a4' | 'a5' | 'thermal'; language: 'en' | 'ta' | 'en_ta'; footer: string; terms: string; show_hallmark: boolean; show_stone_weight: boolean };
  loyalty: { enabled: boolean; points_per_1000: number };
};

type State = {
  me: Me | null;
  locationId: number | null;
  supportSessionId: number | null;
  setMe: (me: Me) => void;
  setLocation: (id: number) => void;
  setSupport: (id: number | null) => void;
  reset: () => void;
};

export const useSession = create<State>()(
  persist(
    (set) => ({
      me: null,
      locationId: null,
      supportSessionId: null,
      setMe: (me) =>
        set((s) => ({
          me,
          // Server is the authority: keep selection only if still assigned.
          locationId: me.current_location_id ?? (me.locations?.some((l) => l.id === s.locationId) ? s.locationId : me.locations?.[0]?.id ?? null),
        })),
      setLocation: (id) => set({ locationId: id }),
      setSupport: (id) => set({ supportSessionId: id }),
      reset: () => set({ me: null, supportSessionId: null }),
    }),
    { name: 'swarna-session', partialize: (s) => ({ locationId: s.locationId, supportSessionId: s.supportSessionId }) },
  ),
);

export const useCan = () => {
  const perms = useSession((s) => s.me?.permissions);
  return (...keys: string[]) => !!perms && keys.some((k) => perms.includes(k));
};

export const useCurrentLocation = () => {
  const me = useSession((s) => s.me);
  const id = useSession((s) => s.locationId);
  return me?.locations?.find((l) => l.id === id) ?? null;
};
