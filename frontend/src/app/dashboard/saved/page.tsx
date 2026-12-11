'use client';

import { RedirectTo } from '@/components/account/RedirectTo';

/** Not offered; back to Home. */
export default function Page() {
  return <RedirectTo href="/dashboard" />;
}
