'use client';

import { useRouter } from 'next/navigation';
import { useEffect } from 'react';
import { Container } from '@/components/ui/Container';
import { SkeletonCard } from '@/components/ui/Skeleton';

/** The old "Earnings" address: customers pay pros in cash; PakFix's commission lives in the Wallet. */
export default function EarningsRedirect() {
  const router = useRouter();
  useEffect(() => {
    router.replace('/pro/wallet');
  }, [router]);
  return (
    <Container className="py-6">
      <SkeletonCard />
    </Container>
  );
}
