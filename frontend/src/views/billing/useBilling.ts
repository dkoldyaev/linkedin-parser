import type { BillingOverview, BillingPayment } from '../../services/billing.types';
import { useCallback, useEffect, useState } from 'react';
import { billingService } from '../../services/billingService';
import { useSearchParams } from 'react-router-dom';

const POLL_INTERVAL_MS = 1500;
const POLL_ATTEMPTS = 20;

export function useBilling(enabled: boolean) {
  const [overview, setOverview] = useState<BillingOverview | null>(null);
  const [loading, setLoading] = useState(enabled);
  const [error, setError] = useState<string | null>(null);
  const [buyingPlan, setBuyingPlan] = useState<string | null>(null);
  const [returnedPayment, setReturnedPayment] = useState<BillingPayment | null>(null);
  const [searchParams, setSearchParams] = useSearchParams();
  const returnedPaymentId = searchParams.get('payment');

  const refresh = useCallback(async () => {
    if (!enabled) return;
    try {
      setError(null);
      setOverview(await billingService.getOverview());
    } catch (err) {
      setError(err instanceof Error ? err.message : 'error');
    } finally {
      setLoading(false);
    }
  }, [enabled]);

  useEffect(() => {
    refresh();
  }, [refresh]);

  // Back from the gateway: the webhook may land a moment later, so poll until the payment is final.
  useEffect(() => {
    if (!enabled || !returnedPaymentId) return undefined;
    let cancelled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    const poll = async (attempt: number) => {
      try {
        const res = await billingService.getPayment(returnedPaymentId);
        if (cancelled) return;
        setReturnedPayment(res.payment);
        if (res.payment.status !== 'pending' || attempt >= POLL_ATTEMPTS) {
          refresh();
          return;
        }
      } catch {
        if (cancelled) return;
      }
      timer = setTimeout(() => poll(attempt + 1), POLL_INTERVAL_MS);
    };
    poll(1);
    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
    };
  }, [enabled, returnedPaymentId, refresh]);

  const buy = useCallback(async (plan: string) => {
    setBuyingPlan(plan);
    setError(null);
    try {
      const res = await billingService.startCheckout(plan);
      window.location.assign(res.checkout_url);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'error');
      setBuyingPlan(null);
    }
  }, []);

  const dismissReturn = useCallback(() => {
    setReturnedPayment(null);
    setSearchParams({}, { replace: true });
  }, [setSearchParams]);

  return { overview, loading, error, buyingPlan, buy, returnedPayment, dismissReturn };
}
