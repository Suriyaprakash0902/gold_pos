import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button, Card, Field, Input, PageHeader } from '@/components/ui';
import { ApiError, errMsg, post } from '@/lib/api';
import { useSession } from '@/store/session';

export default function Profile() {
  const me = useSession((s) => s.me);
  const [f, setF] = useState({ current_password: '', password: '', password_confirmation: '' });
  const [errs, setErrs] = useState<Record<string, string[]>>({});
  const [mfa, setMfa] = useState<{ secret: string; otpauth_uri: string } | null>(null);
  const [code, setCode] = useState('');
  const pw = useMutation({ mutationFn: () => post<{ message: string }>('/auth/password', f), onSuccess: (r) => { toast.success(r.message); setF({ current_password: '', password: '', password_confirmation: '' }); setErrs({}); },
    onError: (e) => { if (e instanceof ApiError) setErrs(e.errors ?? {}); toast.error(errMsg(e)); } });
  const setup = useMutation({ mutationFn: () => post<{ data: { secret: string; otpauth_uri: string } }>('/auth/mfa/setup'), onSuccess: (r) => setMfa(r.data), onError: (e) => toast.error(errMsg(e)) });
  const enable = useMutation({ mutationFn: () => post<{ message: string }>('/auth/mfa/enable', { code }), onSuccess: (r) => { toast.success(r.message); setMfa(null); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <div className="mx-auto max-w-2xl space-y-4 p-4 lg:p-6">
      <PageHeader title="Password & security" subtitle={me?.user.email} />
      <Card title="Change password">
        <div className="grid gap-3">
          <Field label="Current password" error={errs.current_password?.[0]}><Input type="password" autoComplete="current-password" value={f.current_password} onChange={(e) => setF({ ...f, current_password: e.target.value })} /></Field>
          <Field label="New password" error={errs.password?.[0]} hint="At least 10 characters with upper & lower case and a number"><Input type="password" autoComplete="new-password" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} /></Field>
          <Field label="Confirm new password"><Input type="password" autoComplete="new-password" value={f.password_confirmation} onChange={(e) => setF({ ...f, password_confirmation: e.target.value })} /></Field>
          <Button className="justify-self-start" loading={pw.isPending} onClick={() => pw.mutate()}>Change password</Button>
        </div>
      </Card>
      <Card title="Two-factor authentication">
        {me?.user.mfa_enabled ? <p className="text-sm text-emerald-700">Enabled ✓</p> : mfa ? (
          <div className="space-y-3 text-sm">
            <p>Add this key in Google Authenticator / Authy (manual entry), then enter the 6-digit code.</p>
            <code className="block break-all rounded bg-slate-100 p-2 text-base tracking-wider">{mfa.secret}</code>
            <div className="flex gap-2"><Input className="w-40" inputMode="numeric" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} placeholder="123456" /><Button loading={enable.isPending} onClick={() => enable.mutate()}>Verify & enable</Button></div>
          </div>
        ) : <Button variant="outline" loading={setup.isPending} onClick={() => setup.mutate()}>Set up authenticator</Button>}
      </Card>
    </div>
  );
}
