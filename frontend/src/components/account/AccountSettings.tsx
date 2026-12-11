'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardBody } from '@/components/ui/Card';
import { Input, Select } from '@/components/ui/Input';
import { useToast } from '@/components/ui/Toast';
import { ApiError, api } from '@/lib/api/client';
import { locationApi } from '@/lib/api/endpoints';
import type { User } from '@/lib/api/types';
import { useAppText, type AppStringKey } from '@/lib/i18n/app-text';
import { useAuthStore } from '@/stores/auth';

type AlertPref = { type: string; for: string; push: boolean };

function fieldErrors(e: unknown): Record<string, string> {
  return e instanceof ApiError ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) : {};
}

/** Name and city, as in the app's Edit profile. Email and phone stay as registered. */
export function EditProfileCard() {
  const t = useAppText();
  const toast = useToast();
  const user = useAuthStore((s) => s.user);
  const setUser = useAuthStore((s) => s.setUser);
  const cities = useQuery({ queryKey: ['cities', 'served'], queryFn: () => locationApi.cities(true), staleTime: 3_600_000 });
  const [name, setName] = useState(user?.name ?? '');
  const [cityId, setCityId] = useState(user?.city?.id ? String(user.city.id) : '');
  const [errors, setErrors] = useState<Record<string, string>>({});

  const save = useMutation({
    mutationFn: () => api.patch<User>('auth/me', { name: name.trim(), ...(cityId ? { city_id: Number(cityId) } : {}) }),
    onSuccess: (updated) => {
      setErrors({});
      setUser(updated);
      toast.success(t('acSaved'));
    },
    onError: (e) => {
      setErrors(fieldErrors(e));
      if (!(e instanceof ApiError) || Object.keys(e.errors).length === 0) toast.error(e instanceof Error ? e.message : t('errorGeneric'));
    },
  });

  return (
    <Card>
      <CardBody className="flex flex-col gap-4">
        <h2 className="font-semibold">{t('acEditProfile')}</h2>
        <Input label={t('fieldName')} value={name} maxLength={80} onChange={(e) => setName(e.target.value)} error={errors.name} />
        <Select label={t('fieldCity')} value={cityId} onChange={(e) => setCityId(e.target.value)} error={errors.city_id}>
          <option value="">—</option>
          {(cities.data ?? []).map((c) => (
            <option key={c.id} value={String(c.id)}>
              {c.name}
            </option>
          ))}
        </Select>
        <p className="text-sm text-ink-500">{t('acEditHint')}</p>
        <Button className="self-start" loading={save.isPending} disabled={name.trim().length < 2} onClick={() => save.mutate()}>
          {t('acSave')}
        </Button>
      </CardBody>
    </Card>
  );
}

/** Change password with the current one; other devices are signed out. */
export function ChangePasswordCard() {
  const t = useAppText();
  const toast = useToast();
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [again, setAgain] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});

  const save = useMutation({
    mutationFn: () => api.post('auth/password', { current_password: current, password: next, password_confirmation: again }),
    onSuccess: () => {
      setErrors({});
      setCurrent('');
      setNext('');
      setAgain('');
      toast.success(t('acPasswordDone'));
    },
    onError: (e) => setErrors(fieldErrors(e)),
  });

  const submit = () => {
    if (next.length < 8) return setErrors({ password: t('acPasswordShort') });
    if (next !== again) return setErrors({ password_confirmation: t('acPasswordMismatch') });
    save.mutate();
  };

  return (
    <Card>
      <CardBody className="flex flex-col gap-4">
        <h2 className="font-semibold">{t('acPassword')}</h2>
        <Input type="password" autoComplete="current-password" label={t('acPasswordCurrent')} value={current} onChange={(e) => setCurrent(e.target.value)} error={errors.current_password} />
        <Input type="password" autoComplete="new-password" label={t('acPasswordNew')} value={next} onChange={(e) => setNext(e.target.value)} error={errors.password} />
        <Input type="password" autoComplete="new-password" label={t('acPasswordConfirm')} value={again} onChange={(e) => setAgain(e.target.value)} error={errors.password_confirmation} />
        <Button className="self-start" loading={save.isPending} disabled={!current || !next} onClick={submit}>
          {t('acPassword')}
        </Button>
      </CardBody>
    </Card>
  );
}

/** Which push alerts reach the phone; the inbox keeps everything. */
export function AlertSettingsCard() {
  const t = useAppText();
  const toast = useToast();
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['alert-prefs'], queryFn: () => api.get<AlertPref[]>('notifications/preferences') });
  const set = useMutation({
    mutationFn: ({ type, on }: { type: string; on: boolean }) => api.patch<AlertPref[]>('notifications/preferences', { push: { [type]: on } }),
    onSuccess: (data) => queryClient.setQueryData(['alert-prefs'], data),
    onError: (e) => toast.error(e instanceof Error ? e.message : t('errorGeneric')),
  });

  return (
    <Card>
      <CardBody className="flex flex-col gap-3">
        <h2 className="font-semibold">{t('acAlerts')}</h2>
        <p className="text-sm text-ink-500">{t('acAlertsHint')}</p>
        <ul className="divide-y divide-line">
          {(query.data ?? []).map((p) => (
            <li key={p.type} className="flex items-center justify-between gap-3 py-2.5 text-sm">
              <span>{t(`acAlert_${p.type}` as AppStringKey)}</span>
              <button
                type="button"
                role="switch"
                aria-checked={p.push}
                aria-label={t(`acAlert_${p.type}` as AppStringKey)}
                disabled={set.isPending}
                onClick={() => set.mutate({ type: p.type, on: !p.push })}
                className={`relative h-6 w-11 shrink-0 rounded-full transition-colors ${p.push ? 'bg-brand-600' : 'bg-ink-300'}`}
              >
                <span
                  className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-all ${p.push ? 'start-[1.375rem]' : 'start-0.5'}`}
                />
              </button>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  );
}
