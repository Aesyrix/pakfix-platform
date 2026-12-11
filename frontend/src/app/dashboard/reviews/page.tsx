'use client';

import { RedirectTo } from '@/components/account/RedirectTo';

/** Rating a job happens on the job's page, under Bookings. */
export default function Page() {
  return <RedirectTo href="/dashboard/bookings" />;
}
