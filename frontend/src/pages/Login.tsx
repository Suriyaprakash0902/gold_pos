import { zodResolver } from '@hookform/resolvers/zod';
import { Scale, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { z } from 'zod';
import { Button, Field, Input } from '@/components/ui';
import { csrf, errMsg, post } from '@/lib/api';
import { useQueryClient } from '@tanstack/react-query';

const schema = z.object({ email: z.string().email('Enter a valid email'), password: z.string().min(1, 'Enter your password'), mfa_code: z.string().optional() });
type F = z.infer<typeof schema>;

export default function Login() {
  const nav = useNavigate();
  const [sp] = useSearchParams();
  const qc = useQueryClient();
  const [mfa, setMfa] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const { register, handleSubmit, formState: { errors, isSubmitting } } = useForm<F>({ resolver: zodResolver(schema) });

  const submit = async (v: F) => {
    setError(null);
    try {
      await csrf();
      const r = await post<{ code?: string; data?: { is_super_admin: boolean } }>('/auth/login', v);
      if (r.code === 'mfa_required') { setMfa(true); return; }
      qc.clear();
      nav(r.data?.is_super_admin ? '/platform' : sp.get('next') || '/', { replace: true });
    } catch (e) { setError(errMsg(e)); }
  };

  return (
    <div className="grid min-h-full lg:grid-cols-2">
      <div className="relative hidden flex-col justify-between overflow-hidden bg-emerald-900 p-10 text-white lg:flex">
        <div className="flex items-center gap-2"><div className="grid size-9 place-items-center rounded-lg bg-emerald-800 text-gold-400"><Scale className="size-5" /></div><span className="text-lg font-semibold">Swarna POS</span></div>
        <div>
          <h1 className="text-3xl font-semibold leading-tight">Billing, stock and old-gold exchange<br />for every counter, every branch.</h1>
          <p className="mt-3 max-w-md text-emerald-100/80">Weight-accurate pricing, purity-wise rates, GST-ready invoices and manager approvals built in.</p>
        </div>
        <div className="flex items-center gap-2 text-sm text-emerald-100/70"><ShieldCheck className="size-4" />Secure sign-in · tenant-isolated data</div>
        <div className="pointer-events-none absolute -right-24 -top-24 size-96 rounded-full bg-gold-500/10" />
      </div>
      <div className="flex items-center justify-center p-6">
        <form onSubmit={handleSubmit(submit)} className="w-full max-w-sm space-y-4">
          <div><h2 className="text-2xl font-semibold text-slate-900">Sign in</h2><p className="text-sm text-slate-500">Use the account given by your business admin.</p></div>
          {error && <div role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>}
          <Field label="Email" error={errors.email?.message}><Input type="email" autoComplete="username" autoFocus {...register('email')} invalid={!!errors.email} /></Field>
          <Field label="Password" error={errors.password?.message}><Input type="password" autoComplete="current-password" {...register('password')} invalid={!!errors.password} /></Field>
          {mfa && <Field label="Authenticator code" hint="6-digit code from your authenticator app"><Input inputMode="numeric" autoFocus maxLength={6} {...register('mfa_code')} /></Field>}
          <Button type="submit" size="lg" className="w-full" loading={isSubmitting}>Sign in</Button>
        </form>
      </div>
    </div>
  );
}
