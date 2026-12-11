'use client';

import { useRouter } from 'next/navigation';
import { useEffect } from 'react';
import { Container } from '@/components/ui/Container';
import { SkeletonCard } from '@/components/ui/Skeleton';

/** An old address that now lives elsewhere. */
export function RedirectTo({ href }: { href: string }) {
  const router = useRouter();
  useEffect(() => {
    router.replace(href);
  }, [router, href]);
  return (
    <Container className="py-6">
      <SkeletonCard />
    </Container>
  );
}
