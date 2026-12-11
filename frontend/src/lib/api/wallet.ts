import type { Money } from './marketplace';
import { api, apiBaseUrl, apiRequest, getToken } from './client';

/** The professional's commission Wallet (`GET pro/wallet`), the app's ProWalletInfo. */
export interface ProWallet {
  owed: Money;
  credit: Money;
  waiting_check: Money;
  limit: Money;
  commission_percent: number;
  blocked: boolean;
  blocked_message: string | null;
  /** Written in the payment note, e.g. PFP-000012. */
  payment_code: string;
  pay_to: { account_title: string; account_number: string; till_id: string; qr_url: string };
  entries: WalletEntry[];
  payments: WalletPayment[];
}

export interface WalletEntry {
  id: string;
  /** commission · payment · reversal · adjustment */
  type: string;
  amount: Money;
  rate: number | null;
  job_total: Money | null;
  booking: { id: string; reference: string; category: string | null } | null;
  note: string | null;
  created_at: string | null;
}

export interface WalletPayment {
  id: string;
  reference: string;
  amount: Money;
  transaction_id: string;
  /** pending · approved · rejected */
  status: string;
  rejection_reason: string | null;
  created_at: string | null;
  reviewed_at: string | null;
}

export interface AdminWalletPayment extends WalletPayment {
  pro: { id: string; name: string; phone: string | null; user_id: string | null; payment_code: string; owed: Money } | null;
  reviewed_by: string | null;
  screenshot_url: string;
}

export interface WalletSettings {
  commission_percent: number;
  block_limit: number;
  account_title: string;
  account_number: string;
  till_id: string;
  qr_url: string;
}

/** "25" or "12.5", for sentences. */
export function percentText(p: number): string {
  return Number.isInteger(p) ? String(p) : String(p);
}

export const walletApi = {
  get: () => api.get<ProWallet>('pro/wallet'),
  /** Report a payment: amount (minor units), JazzCash transaction ID and a screenshot. */
  report: (amountMinor: number, transactionId: string, screenshot: File) => {
    const form = new FormData();
    form.append('amount_minor', String(amountMinor));
    form.append('transaction_id', transactionId.trim());
    form.append('screenshot', screenshot);
    return api.post<WalletPayment>('pro/wallet/payments', form);
  },
};

export const adminWalletApi = {
  payments: (status: 'pending' | 'approved' | 'rejected') =>
    apiRequest<{ payments: AdminWalletPayment[]; counts: Record<string, number> }>('admin/wallet/payments', { query: { status } }).then((r) => r.data),
  approve: (id: string, receivedMinor?: number) =>
    apiRequest<WalletPayment>(`admin/wallet/payments/${id}/approve`, { method: 'POST', body: receivedMinor ? { received_minor: receivedMinor } : {} }),
  reject: (id: string, reason: string) =>
    apiRequest<WalletPayment>(`admin/wallet/payments/${id}/reject`, { method: 'POST', body: { reason } }),
  balances: () =>
    api.get<Array<{ pro: AdminWalletPayment['pro']; owed: Money; blocked: boolean }>>('admin/wallet/balances'),
  settings: () => api.get<WalletSettings>('admin/wallet/settings'),
  updateSettings: (input: Omit<WalletSettings, 'qr_url'>) =>
    apiRequest<WalletSettings>('admin/wallet/settings', { method: 'PATCH', body: input }),
  uploadQr: (file: File) => {
    const form = new FormData();
    form.append('qr', file);
    return api.post<WalletSettings>('admin/wallet/settings/qr', form);
  },
  /** The screenshot is private: fetched with the sign-in token and shown as a local URL. */
  screenshotUrl: async (path: string): Promise<string> => {
    const token = getToken();
    const response = await fetch(`${apiBaseUrl()}/${path.replace(/^\/?api\/v1\//, '')}`, {
      headers: { Accept: 'image/*', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
      credentials: 'include',
    });
    if (!response.ok) throw new Error('screenshot');
    return URL.createObjectURL(await response.blob());
  },
};
