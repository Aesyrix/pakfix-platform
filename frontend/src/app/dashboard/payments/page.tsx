'use client';

import { RedirectTo } from '@/components/account/RedirectTo';

/** Jobs are paid in cash; the amounts are on each booking. */
export default function Page() {
  return <RedirectTo href="/dashboard/bookings" />;
}
