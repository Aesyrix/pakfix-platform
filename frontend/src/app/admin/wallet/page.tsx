'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ImagePlus } from 'lucide-react';
import { useState } from 'react';
import { formatAdminDate } from '@/components/admin/AdminBits';
import { AdminPageHeader } from '@/components/admin/AdminShell';
import { useT } from '@/components/i18n/LocaleProvider';
import { MoneyField, rupeesToMinor } from '@/components/jobs/JobDialogs';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Card, CardBody } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { ErrorState } from '@/components/ui/ErrorState';
import { Input, Select, Textarea } from '@/components/ui/Input';
import { SkeletonCard } from '@/components/ui/Skeleton';
import { useToast } from '@/components/ui/Toast';
import { ApiError } from '@/lib/api/client';
import { adminWalletApi, type AdminWalletPayment, type WalletSettings } from '@/lib/api/wallet';

type Tab = 'pending' | 'approved' | 'rejected' | 'balances' | 'settings';

/**
 * Admin › Wallet: check the commission payments professionals report against
 * the JazzCash business statement (approve, or reject with a reason they
 * see), see who owes what, and change the rate, the limit, the account
 * details and the payment QR.
 */
export default function AdminWalletPage() {
  const t = useT();
  const [tab, setTab] = useState<Tab>('pending');

  return (
    <>
      <AdminPageHeader
        title={t('Wallet', 'والیٹ')}
        description={t(
          'Professionals owe PakFix its commission on each confirmed job and pay it to the JazzCash account. Check each reported payment in the JazzCash business statement by its transaction ID before approving it. Approving clears it from what they owe; at the limit they get no new jobs.',
          'پروفیشنلز ہر مکمل کام پر پاک فکس کا کمیشن جاز کیش اکاؤنٹ میں ادا کرتے ہیں۔ منظوری سے پہلے ہر ادائیگی کو ٹرانزیکشن آئی ڈی سے جاز کیش بزنس اسٹیٹمنٹ میں چیک کریں۔ منظوری سے واجب رقم کم ہو جاتی ہے؛ حد پر پہنچنے پر انہیں نئے کام نہیں ملتے۔'
        )}
      />
      <div className="mb-4 max-w-xs">
        <Select label={t('Show', 'دکھائیں')} value={tab} onChange={(event) => setTab(event.target.value as Tab)}>
          <option value="pending">{t('Payments to check', 'چیک کرنے والی ادائیگیاں')}</option>
          <option value="approved">{t('Approved payments', 'منظور شدہ ادائیگیاں')}</option>
          <option value="rejected">{t('Rejected payments', 'مسترد ادائیگیاں')}</option>
          <option value="balances">{t('Who owes commission', 'کس کے ذمے کمیشن ہے')}</option>
          <option value="settings">{t('Rate, limit and payment details', 'شرح، حد اور ادائیگی کی تفصیل')}</option>
        </Select>
      </div>
      {tab === 'balances' ? <Balances /> : tab === 'settings' ? <SettingsForm /> : <Payments status={tab} />}
    </>
  );
}

function Payments({ status }: { status: 'pending' | 'approved' | 'rejected' }) {
  const t = useT();
  const query = useQuery({ queryKey: ['admin-wallet-payments', status], queryFn: () => adminWalletApi.payments(status) });

  if (query.isPending) return <SkeletonCard />;
  if (query.isError || !query.data) {
    return <ErrorState description={t('The payments could not be loaded.', 'ادائیگیاں لوڈ نہیں ہو سکیں۔')} onRetry={() => query.refetch()} />;
  }
  if (query.data.payments.length === 0) {
    return <EmptyState title={t('Nothing here', 'یہاں کچھ نہیں')} description={t('No payments with that status.', 'اس حالت کی کوئی ادائیگی نہیں۔')} />;
  }
  return (
    <ul className="flex flex-col gap-3">
      {query.data.payments.map((p) => (
        <li key={p.id}>
          <PaymentCard payment={p} />
        </li>
      ))}
    </ul>
  );
}

function PaymentCard({ payment: p }: { payment: AdminWalletPayment }) {
  const t = useT();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [received, setReceived] = useState('');
  const [reason, setReason] = useState('');
  const [rejecting, setRejecting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const shot = useQuery({ queryKey: ['admin-wallet-shot', p.id], queryFn: () => adminWalletApi.screenshotUrl(p.screenshot_url), staleTime: Infinity });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin-wallet-payments'] });
    void queryClient.invalidateQueries({ queryKey: ['admin-overview'] });
  };
  const approve = useMutation({
    mutationFn: () => adminWalletApi.approve(p.id, rupeesToMinor(received) ?? undefined),
    onSuccess: () => {
      toast.success(t('Approved. It now counts in their Wallet.', 'منظور۔ اب یہ ان کے والیٹ میں شامل ہے۔'));
      refresh();
    },
    onError: (e) => setError(e instanceof ApiError ? (Object.values(e.errors)[0]?.[0] ?? e.message) : t('Could not save.', 'محفوظ نہیں ہو سکا۔')),
  });
  const reject = useMutation({
    mutationFn: () => adminWalletApi.reject(p.id, reason.trim()),
    onSuccess: () => {
      toast.success(t('Rejected. They have been told why.', 'مسترد۔ انہیں وجہ بتا دی گئی ہے۔'));
      refresh();
    },
    onError: (e) => setError(e instanceof ApiError ? (e.errors.reason?.[0] ?? e.message) : t('Could not save.', 'محفوظ نہیں ہو سکا۔')),
  });

  return (
    <Card>
      <CardBody className="grid gap-4 sm:grid-cols-[1fr_220px]">
        <div className="flex flex-col gap-2 text-sm">
          <div className="flex flex-wrap items-center gap-2">
            <p className="text-lg font-bold">{p.amount.display}</p>
            <Badge tone={p.status === 'approved' ? 'brand' : p.status === 'rejected' ? 'danger' : 'warn'}>
              {p.status === 'approved' ? t('Approved', 'منظور') : p.status === 'rejected' ? t('Rejected', 'مسترد') : t('To check', 'چیک کرنا ہے')}
            </Badge>
          </div>
          <p>
            <span className="text-ink-500">{t('Transaction ID', 'ٹرانزیکشن آئی ڈی')}: </span>
            <span className="font-mono font-semibold" dir="ltr">{p.transaction_id}</span>
          </p>
          {p.pro ? (
            <>
              <p>
                <span className="text-ink-500">{t('Professional', 'پروفیشنل')}: </span>
                <span className="font-semibold">{p.pro.name}</span>
                {p.pro.phone ? <span dir="ltr"> · {p.pro.phone}</span> : null}
              </p>
              <p>
                <span className="text-ink-500">{t('Payment ID', 'پیمنٹ آئی ڈی')}: </span>
                <span className="font-mono font-semibold" dir="ltr">{p.pro.payment_code}</span>
                <span className="text-ink-500"> · {t('Owes now', 'اب واجب')}: </span>
                <span className="font-semibold">{p.pro.owed.display}</span>
              </p>
            </>
          ) : null}
          <p className="text-ink-500">
            {t('Reported', 'رپورٹ کی گئی')}: {formatAdminDate(p.created_at)}
            {p.reviewed_at ? ` · ${t('Checked', 'چیک کی گئی')}: ${formatAdminDate(p.reviewed_at)}${p.reviewed_by ? ` (${p.reviewed_by})` : ''}` : ''}
          </p>
          {p.rejection_reason ? <p className="text-danger-700">{p.rejection_reason}</p> : null}

          {p.status === 'pending' ? (
            <div className="mt-2 flex flex-col gap-3">
              <MoneyField
                label={t('Amount received, if different (optional)', 'موصول رقم، اگر مختلف ہو (اختیاری)')}
                value={received}
                onChange={setReceived}
              />
              {rejecting ? (
                <Textarea
                  label={t('Why it is rejected (they see this)', 'مسترد کرنے کی وجہ (انہیں نظر آئے گی)')}
                  rows={2}
                  maxLength={300}
                  value={reason}
                  onChange={(event) => setReason(event.target.value)}
                />
              ) : null}
              {error ? <p role="alert" className="text-danger-600">{error}</p> : null}
              <div className="flex flex-wrap gap-2">
                {!rejecting ? (
                  <Button onClick={() => approve.mutate()} loading={approve.isPending}>
                    {t('Found in statement: approve', 'اسٹیٹمنٹ میں مل گئی: منظور کریں')}
                  </Button>
                ) : null}
                {rejecting ? (
                  <>
                    <Button variant="danger" onClick={() => reject.mutate()} loading={reject.isPending} disabled={reason.trim().length < 5}>
                      {t('Reject', 'مسترد کریں')}
                    </Button>
                    <Button variant="ghost" onClick={() => setRejecting(false)}>
                      {t('Back', 'واپس')}
                    </Button>
                  </>
                ) : (
                  <Button variant="secondary" onClick={() => setRejecting(true)}>
                    {t('Not found: reject', 'نہیں ملی: مسترد کریں')}
                  </Button>
                )}
              </div>
            </div>
          ) : null}
        </div>
        <div>
          {shot.data ? (
            <a href={shot.data} target="_blank" rel="noreferrer">
              {/* eslint-disable-next-line @next/next/no-img-element -- a private screenshot loaded with the admin's token */}
              <img src={shot.data} alt={t('Payment screenshot', 'ادائیگی کا اسکرین شاٹ')} className="max-h-96 w-full rounded-xl border border-line object-contain" />
            </a>
          ) : shot.isError ? (
            <p className="text-sm text-danger-600">{t('The screenshot could not be loaded.', 'اسکرین شاٹ لوڈ نہیں ہو سکا۔')}</p>
          ) : (
            <SkeletonCard />
          )}
        </div>
      </CardBody>
    </Card>
  );
}

function Balances() {
  const t = useT();
  const query = useQuery({ queryKey: ['admin-wallet-balances'], queryFn: adminWalletApi.balances });
  if (query.isPending) return <SkeletonCard />;
  if (query.isError || !query.data) return <ErrorState description={t('Could not load.', 'لوڈ نہیں ہو سکا۔')} onRetry={() => query.refetch()} />;
  if (query.data.length === 0) {
    return <EmptyState title={t('Nobody owes commission', 'کسی کے ذمے کمیشن نہیں')} description={t('All clear.', 'سب صاف ہے۔')} />;
  }
  return (
    <Card>
      <ul className="divide-y divide-line">
        {query.data.map((row) => (
          <li key={row.pro?.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
            <div>
              <p className="font-semibold">{row.pro?.name}</p>
              <p className="text-ink-500" dir="ltr">
                {row.pro?.payment_code}
                {row.pro?.phone ? ` · ${row.pro.phone}` : ''}
              </p>
            </div>
            <div className="flex items-center gap-2">
              <span className="font-bold">{row.owed.display}</span>
              {row.blocked ? <Badge tone="danger">{t('No new jobs', 'نئے کام بند')}</Badge> : null}
            </div>
          </li>
        ))}
      </ul>
    </Card>
  );
}

function SettingsForm() {
  const t = useT();
  const query = useQuery({ queryKey: ['admin-wallet-settings'], queryFn: adminWalletApi.settings });
  if (query.isPending) return <SkeletonCard />;
  if (query.isError || !query.data) return <ErrorState description={t('Could not load.', 'لوڈ نہیں ہو سکا۔')} onRetry={() => query.refetch()} />;
  return <SettingsEditor initial={query.data} />;
}

function SettingsEditor({ initial }: { initial: WalletSettings }) {
  const t = useT();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [values, setValues] = useState({
    commission_percent: String(initial.commission_percent),
    block_limit: String(initial.block_limit),
    account_title: initial.account_title,
    account_number: initial.account_number,
    till_id: initial.till_id,
  });
  const [qrUrl, setQrUrl] = useState(initial.qr_url);
  const [errors, setErrors] = useState<Record<string, string>>({});

  const save = useMutation({
    mutationFn: () =>
      adminWalletApi.updateSettings({
        commission_percent: Number(values.commission_percent),
        block_limit: Number(values.block_limit),
        account_title: values.account_title,
        account_number: values.account_number,
        till_id: values.till_id,
      }),
    onSuccess: (r) => {
      setErrors({});
      queryClient.setQueryData(['admin-wallet-settings'], r.data);
      toast.success(t('Saved. Professionals see the new details now.', 'محفوظ۔ پروفیشنلز کو نئی تفصیل اب نظر آئے گی۔'));
    },
    onError: (e) => setErrors(e instanceof ApiError ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) : {}),
  });
  const upload = useMutation({
    mutationFn: (file: File) => adminWalletApi.uploadQr(file),
    onSuccess: (r) => {
      setQrUrl(r.qr_url);
      toast.success(t('QR changed.', 'QR تبدیل ہو گیا۔'));
    },
    onError: (e) => toast.error(e instanceof ApiError ? (e.errors.qr?.[0] ?? e.message) : t('Could not upload.', 'اپ لوڈ نہیں ہو سکا۔')),
  });

  const field = (key: keyof typeof values, label: string, hint?: string) => (
    <Input
      label={label}
      hint={hint}
      value={values[key]}
      onChange={(event) => setValues((v) => ({ ...v, [key]: event.target.value }))}
      error={errors[key]}
    />
  );

  return (
    <div className="grid max-w-3xl gap-4 md:grid-cols-2">
      <Card>
        <CardBody className="flex flex-col gap-4">
          {field('commission_percent', t('Commission (%)', 'کمیشن (٪)'), t('Of each confirmed job’s total. 0 makes PakFix free.', 'ہر مکمل کام کی کل رقم کا۔ 0 پر پاک فکس مفت۔'))}
          {field('block_limit', t('Stop new jobs at (Rs)', 'نئے کام روکیں (روپے)'), t('When a professional owes this much. 0 never stops.', 'جب پروفیشنل کے ذمے اتنی رقم ہو۔ 0 پر کبھی نہیں رکتے۔'))}
          {field('account_title', t('Account title', 'اکاؤنٹ ٹائٹل'))}
          {field('account_number', t('Account number', 'اکاؤنٹ نمبر'))}
          {field('till_id', t('Till ID (optional)', 'ٹِل آئی ڈی (اختیاری)'))}
          <Button className="self-start" loading={save.isPending} onClick={() => save.mutate()}>
            {t('Save', 'محفوظ کریں')}
          </Button>
        </CardBody>
      </Card>
      <Card>
        <CardBody className="flex flex-col gap-3">
          <p className="font-semibold">{t('Payment QR', 'ادائیگی کا QR')}</p>
          {/* eslint-disable-next-line @next/next/no-img-element -- the QR is served by the API */}
          <img src={qrUrl} alt="QR" className="max-h-80 w-auto self-center rounded-xl border border-line" />
          <label className="inline-flex min-h-11 cursor-pointer items-center gap-2 self-start rounded-[var(--radius-control)] border border-line bg-surface px-4 text-sm font-semibold hover:bg-surface-muted">
            <ImagePlus className="h-4 w-4" aria-hidden="true" />
            {upload.isPending ? t('Uploading…', 'اپ لوڈ ہو رہا ہے…') : t('Change QR', 'QR تبدیل کریں')}
            <input
              type="file"
              accept="image/jpeg,image/png,image/webp"
              className="sr-only"
              onChange={(event) => {
                const file = event.target.files?.[0];
                if (file) upload.mutate(file);
              }}
            />
          </label>
        </CardBody>
      </Card>
    </div>
  );
}
