'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, ImagePlus, Send } from 'lucide-react';
import { useRouter } from 'next/navigation';
import { useEffect, useMemo, useState } from 'react';
import { MoneyField, rupeesToMinor } from '@/components/jobs/JobDialogs';
import { Button } from '@/components/ui/Button';
import { Card, CardBody } from '@/components/ui/Card';
import { Container } from '@/components/ui/Container';
import { ErrorState } from '@/components/ui/ErrorState';
import { Input } from '@/components/ui/Input';
import { SkeletonCard } from '@/components/ui/Skeleton';
import { useToast } from '@/components/ui/Toast';
import { ApiError } from '@/lib/api/client';
import { walletApi, type ProWallet } from '@/lib/api/wallet';
import { useAppText } from '@/lib/i18n/app-text';

/**
 * Paying PakFix (the app's WalletPayScreen): send the money (QR, account,
 * till ID and the pro's payment ID, each copyable), then report it.
 */
export default function WalletPayPage() {
  const t = useAppText();
  const wallet = useQuery({ queryKey: ['pro-wallet'], queryFn: walletApi.get, staleTime: 15_000 });

  return (
    <Container className="max-w-2xl py-6 sm:py-8">
      <h1 className="mb-5 font-display text-2xl font-bold">{t('walPayTitle')}</h1>
      {wallet.isPending ? (
        <SkeletonCard />
      ) : wallet.isError || !wallet.data ? (
        <ErrorState description={t('errorGeneric')} onRetry={() => wallet.refetch()} />
      ) : (
        <PayForm wallet={wallet.data} />
      )}
    </Container>
  );
}

function PayForm({ wallet: w }: { wallet: ProWallet }) {
  const t = useAppText();
  const toast = useToast();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [amount, setAmount] = useState(w.owed.minor > 0 ? String(Math.floor(w.owed.minor / 100)) : '');
  const [transaction, setTransaction] = useState('');
  const [screenshot, setScreenshot] = useState<File | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  // A local preview of the chosen screenshot, released when it changes.
  const preview = useMemo(() => (screenshot ? URL.createObjectURL(screenshot) : null), [screenshot]);
  useEffect(() => () => {
    if (preview) URL.revokeObjectURL(preview);
  }, [preview]);

  async function submit() {
    const minor = rupeesToMinor(amount);
    const next: Record<string, string> = {};
    if (!minor || minor < 100) next.amount_minor = t('walNeedAmount');
    if (transaction.trim().length < 6) next.transaction_id = t('walNeedTransaction');
    if (!screenshot) next.screenshot = t('walNeedScreenshot');
    setErrors(next);
    if (Object.keys(next).length > 0 || !minor || !screenshot) return;

    setBusy(true);
    try {
      await walletApi.report(minor, transaction, screenshot);
      await queryClient.invalidateQueries({ queryKey: ['pro-wallet'] });
      toast.success(t('walSent'));
      router.push('/pro/wallet');
    } catch (e) {
      if (e instanceof ApiError && Object.keys(e.errors).length > 0) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])));
      } else {
        setErrors({ form: e instanceof ApiError ? e.message : t('errorGeneric') });
      }
    } finally {
      setBusy(false);
    }
  }

  const formError = errors.form ?? errors.payment;

  return (
    <div className="flex flex-col gap-6">
      <section className="flex flex-col gap-3">
        <h2 className="font-display text-xl font-bold">{t('walPayStep1')}</h2>
        <p className="text-ink-500">{t('walPayStep1Body')}</p>
        <Card>
          <CardBody className="flex flex-col gap-2">
            {w.pay_to.qr_url ? (
              <a href={w.pay_to.qr_url} target="_blank" rel="noreferrer" className="self-center">
                {/* eslint-disable-next-line @next/next/no-img-element -- the QR is served by the API */}
                <img src={w.pay_to.qr_url} alt="JazzCash QR" className="max-h-80 w-auto rounded-xl" />
              </a>
            ) : null}
            <CopyRow label={t('walAccountTitle')} value={w.pay_to.account_title} copyable={false} />
            <CopyRow label={t('walAccountNumber')} value={w.pay_to.account_number} />
            {w.pay_to.till_id ? <CopyRow label={t('walTillId')} value={w.pay_to.till_id} /> : null}
            <hr className="my-2 border-line" />
            <CopyRow label={t('walPaymentId')} value={w.payment_code} strong />
            <p className="text-sm text-ink-500">{t('walPaymentIdHelp')}</p>
          </CardBody>
        </Card>
      </section>

      <section className="flex flex-col gap-4">
        <h2 className="font-display text-xl font-bold">{t('walPayStep2')}</h2>
        <MoneyField label={t('walAmountPaid')} value={amount} onChange={setAmount} error={errors.amount_minor} />
        <Input
          label={t('walTransactionId')}
          value={transaction}
          maxLength={40}
          onChange={(e) => setTransaction(e.target.value.toUpperCase())}
          error={errors.transaction_id}
        />
        <div className="flex flex-col gap-2">
          <p className="font-semibold">{t('walScreenshot')}</p>
          {/* eslint-disable-next-line @next/next/no-img-element -- a local preview */}
          {preview ? <img src={preview} alt="" className="max-h-72 w-auto self-start rounded-xl border border-line" /> : null}
          <label className="inline-flex min-h-11 cursor-pointer items-center gap-2 self-start rounded-[var(--radius-control)] border border-line bg-surface px-4 text-sm font-semibold hover:bg-surface-muted">
            <ImagePlus className="h-4 w-4" aria-hidden="true" />
            {screenshot ? t('walScreenshotChange') : t('walScreenshotAdd')}
            <input
              type="file"
              accept="image/jpeg,image/png,image/webp"
              className="sr-only"
              onChange={(e) => {
                const file = e.target.files?.[0] ?? null;
                setScreenshot(file);
                setErrors((current) => Object.fromEntries(Object.entries(current).filter(([k]) => k !== 'screenshot')));
              }}
            />
          </label>
          {errors.screenshot ? <p className="text-sm text-danger-600">{errors.screenshot}</p> : null}
        </div>
        {formError ? (
          <p role="alert" className="rounded-xl bg-danger-50 p-3 text-sm text-danger-700">
            {formError}
          </p>
        ) : null}
        <Button size="lg" block loading={busy} onClick={submit}>
          <Send className="h-5 w-5" aria-hidden="true" />
          {t('walSubmit')}
        </Button>
      </section>
    </div>
  );
}

function CopyRow({ label, value, copyable = true, strong = false }: { label: string; value: string; copyable?: boolean; strong?: boolean }) {
  const t = useAppText();
  const toast = useToast();
  return (
    <div className="flex items-center justify-between gap-3">
      <div className="min-w-0">
        <p className="text-sm text-ink-500">{label}</p>
        <p className={strong ? 'font-display text-xl font-extrabold' : 'text-lg font-bold'} dir="ltr">
          {value}
        </p>
      </div>
      {copyable ? (
        <button
          type="button"
          aria-label={`${t('walCopied')}: ${label}`}
          onClick={() => {
            void navigator.clipboard?.writeText(value);
            toast.success(t('walCopied'));
          }}
          className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full hover:bg-surface-muted"
        >
          <Copy className="h-5 w-5" aria-hidden="true" />
        </button>
      ) : null}
    </div>
  );
}
