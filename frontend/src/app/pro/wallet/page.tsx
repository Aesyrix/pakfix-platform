'use client';

import { useQuery } from '@tanstack/react-query';
import { Clock, TriangleAlert, Wallet } from 'lucide-react';
import Link from 'next/link';
import { useLocale } from '@/components/i18n/LocaleProvider';
import { formatWhen } from '@/components/jobs/JobParts';
import { Badge } from '@/components/ui/Badge';
import { ButtonLink } from '@/components/ui/Button';
import { Card, CardBody } from '@/components/ui/Card';
import { Container } from '@/components/ui/Container';
import { ErrorState } from '@/components/ui/ErrorState';
import { SkeletonCard } from '@/components/ui/Skeleton';
import { percentText, walletApi, type WalletEntry, type WalletPayment } from '@/lib/api/wallet';
import { useAppText } from '@/lib/i18n/app-text';
import { cn } from '@/lib/utils/cn';

/**
 * The professional's Wallet (the app's WalletScreen): what they owe PakFix in
 * commission, the limit at which new jobs stop, Pay now, each job's share and
 * the payments they reported.
 */
export default function ProWalletPage() {
  const t = useAppText();
  const { locale } = useLocale();
  const wallet = useQuery({ queryKey: ['pro-wallet'], queryFn: walletApi.get, staleTime: 15_000 });

  if (wallet.isPending) {
    return (
      <Container className="max-w-2xl py-6">
        <SkeletonCard />
      </Container>
    );
  }
  if (wallet.isError || !wallet.data) {
    return (
      <Container className="max-w-2xl py-6">
        <ErrorState description={t('errorGeneric')} onRetry={() => wallet.refetch()} />
      </Container>
    );
  }

  const w = wallet.data;
  const progress = w.limit.minor > 0 ? Math.min(1, w.owed.minor / w.limit.minor) : 0;

  return (
    <Container className="max-w-2xl py-6 sm:py-8">
      <h1 className="mb-5 font-display text-2xl font-bold">{t('walTitle')}</h1>

      <Card className={cn(w.blocked && 'border-danger-200 bg-danger-50')}>
        <CardBody className="flex flex-col gap-3">
          <p className="text-sm font-semibold text-ink-500">{t('walOwed')}</p>
          <p className="font-display text-4xl font-extrabold">{w.owed.display}</p>
          {w.credit.minor > 0 ? <p className="text-sm">{t('walCredit', { amount: w.credit.display })}</p> : null}
          {w.limit.minor > 0 ? (
            <div>
              <div className="h-2 overflow-hidden rounded-full bg-surface-muted" aria-hidden="true">
                <div
                  className={cn('h-full rounded-full', w.blocked ? 'bg-danger-600' : progress >= 0.7 ? 'bg-warn-500' : 'bg-brand-600')}
                  style={{ width: `${progress * 100}%` }}
                />
              </div>
              <p className="mt-1 text-sm text-ink-500">{t('walLimit', { limit: w.limit.display })}</p>
            </div>
          ) : null}
          {w.blocked ? (
            <div className="flex items-start gap-2 text-danger-700" role="alert">
              <TriangleAlert className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
              <div>
                <p className="font-semibold">{t('walBlockedTitle')}</p>
                {w.blocked_message ? <p className="text-ink-800">{w.blocked_message}</p> : null}
              </div>
            </div>
          ) : null}
          {w.waiting_check.minor > 0 ? (
            <Badge tone="warn" className="self-start">
              <Clock className="me-1 inline h-3.5 w-3.5" aria-hidden="true" />
              {t('walWaiting', { amount: w.waiting_check.display })}
            </Badge>
          ) : null}
          <p className="text-sm text-ink-500">{t('walRule', { percent: percentText(w.commission_percent) })}</p>
          {/* Only when something is left to pay: no paying in advance. */}
          {w.owed.minor - w.waiting_check.minor > 0 ? (
            <ButtonLink href="/pro/wallet/pay" size="lg" block>
              <Wallet className="h-5 w-5" aria-hidden="true" />
              {t('walPayNow')}
            </ButtonLink>
          ) : null}
        </CardBody>
      </Card>

      <h2 className="mb-2 mt-8 font-display text-lg font-bold">{t('walJobsTitle')}</h2>
      {w.entries.length === 0 ? (
        <p className="text-ink-500">{t('walJobsEmpty')}</p>
      ) : (
        <Card>
          <ul className="divide-y divide-line">
            {w.entries.map((e) => (
              <EntryRow key={e.id} entry={e} locale={locale} />
            ))}
          </ul>
        </Card>
      )}

      {w.payments.length > 0 ? (
        <>
          <h2 className="mb-2 mt-8 font-display text-lg font-bold">{t('walPaymentsTitle')}</h2>
          <Card>
            <ul className="divide-y divide-line">
              {w.payments.map((p) => (
                <PaymentRow key={p.id} payment={p} locale={locale} />
              ))}
            </ul>
          </Card>
        </>
      ) : null}
    </Container>
  );
}

function EntryRow({ entry: e, locale }: { entry: WalletEntry; locale: string }) {
  const t = useAppText();
  const owed = e.amount.minor > 0;
  const title =
    e.type === 'commission'
      ? [e.booking?.category, e.booking?.reference].filter(Boolean).join(' · ')
      : e.type === 'payment'
        ? t('walEntryPayment')
        : e.type === 'reversal'
          ? t('walEntryReversal')
          : t('walEntryAdjustment');
  const detail =
    e.type === 'commission' && e.job_total
      ? t('walEntryCommission', { percent: percentText(e.rate ?? 0), total: e.job_total.display })
      : (e.booking?.reference ?? e.note);
  const body = (
    <div className="flex items-center justify-between gap-3 px-4 py-3">
      <div className="min-w-0">
        <p className="truncate font-semibold">{title}</p>
        <p className="text-sm text-ink-500">{[detail, formatWhen(e.created_at, locale)].filter(Boolean).join(' · ')}</p>
      </div>
      <p className={cn('shrink-0 font-bold', owed ? 'text-ink-900' : 'text-brand-700')}>
        {owed ? '+' : '−'} {e.amount.display}
      </p>
    </div>
  );
  return <li>{e.booking ? <Link href={`/pro/bookings/view?id=${e.booking.id}`} className="block hover:bg-surface-muted">{body}</Link> : body}</li>;
}

function PaymentRow({ payment: p, locale }: { payment: WalletPayment; locale: string }) {
  const t = useAppText();
  const [label, tone] =
    p.status === 'approved'
      ? [t('walStatusApproved'), 'brand' as const]
      : p.status === 'rejected'
        ? [t('walStatusRejected'), 'danger' as const]
        : [t('walStatusPending'), 'warn' as const];
  return (
    <li className="px-4 py-3">
      <div className="flex items-center justify-between gap-3">
        <p className="font-bold">{p.amount.display}</p>
        <Badge tone={tone}>{label}</Badge>
      </div>
      <p className="text-sm text-ink-500">{[p.transaction_id, formatWhen(p.created_at, locale)].filter(Boolean).join(' · ')}</p>
      {p.status === 'rejected' && p.rejection_reason ? <p className="text-sm text-danger-600">{p.rejection_reason}</p> : null}
    </li>
  );
}
