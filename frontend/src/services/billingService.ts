import { ApiClient, apiClient as defaultApiClient } from './apiClient';
import type { BillingOverview, CheckoutResponse, PaymentStatusResponse } from './billing.types';

export class BillingService {
  private readonly client: ApiClient;

  constructor(client: ApiClient) {
    this.client = client;
  }

  getOverview(): Promise<BillingOverview> {
    return this.client.get<BillingOverview>('/api/v2/billing');
  }

  startCheckout(plan: string): Promise<CheckoutResponse> {
    return this.client.post<CheckoutResponse>('/api/v2/billing/checkout', { plan });
  }

  getPayment(id: string): Promise<PaymentStatusResponse> {
    return this.client.get<PaymentStatusResponse>(
      `/api/v2/billing/payments/${encodeURIComponent(id)}`,
    );
  }
}

export const billingService = new BillingService(defaultApiClient);
