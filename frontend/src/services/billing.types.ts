export interface BillingPlan {
  code: string;
  title: string;
  scorings: number;
  /** Minor units (cents) */
  price: number;
  currency: string;
  period_days: number;
}

export interface BillingGrant {
  plan: string;
  scorings_total: number;
  scorings_used: number;
  scorings_remaining: number;
  valid_from: string;
  valid_until: string;
}

export interface BillingQuota {
  enabled: boolean;
  unlimited: boolean;
  free_per_day: number;
  free_used_today: number;
  free_remaining_today: number;
  free_resets_at: string;
  paid_remaining: number;
  /** null = no limit */
  remaining: number | null;
  grants: BillingGrant[];
}

export type BillingPaymentStatus = 'pending' | 'paid' | 'failed' | 'canceled';

export interface BillingPayment {
  id: string;
  plan: string;
  scorings: number;
  period_days: number;
  amount: number;
  currency: string;
  gateway: string;
  status: BillingPaymentStatus;
  created_at: string;
  paid_at: string | null;
}

export interface BillingOverview {
  quota: BillingQuota;
  plans: BillingPlan[];
  gateway: string;
  payments: BillingPayment[];
}

export interface CheckoutResponse {
  payment: BillingPayment;
  checkout_url: string;
}

export interface PaymentStatusResponse {
  payment: BillingPayment;
  quota: BillingQuota;
}
