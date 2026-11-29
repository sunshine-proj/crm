<script setup lang="ts">
import { onMounted, reactive, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { parseAmount } from "../lib/construction";
import { formatMinor, giftCardCode, paymentStatusLabels, providerLabels, refundableMinor, type OrderPayment, type OrderPayments } from "../lib/payments";
import { moduleSetting } from "../lib/modules";

/**
 * Payments of one online order: start one (card link, bank transfer, cash on delivery), spend a gift card on it,
 * capture, refund. A refund of a gift card payment goes back onto the card.
 */
const props = defineProps<{ orderId: number; open: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const view = ref<OrderPayments | null>(null);
const errorMessage = ref("");
const notice = ref("");
const started = ref<{ method: string; client_secret?: string; instructions?: string } | null>(null);
const refund = reactive<Record<number, { amount: string; reason: string }>>({});
const giftCards = moduleSetting("payments", "gift_cards") === true;
const giftCard = ref("");

async function load() {
  try {
    view.value = await apiRequest<OrderPayments>(`/payments/orders/${props.orderId}`);
    for (const payment of view.value.payments) refund[payment.id] ??= { amount: "", reason: "" };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the payments.");
  }
}

async function act(action: () => Promise<unknown>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
    emit("changed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

const start = (method: string) => act(async () => (started.value = await apiRequest(`/payments/orders/${props.orderId}/start`, { method: "POST", body: JSON.stringify({ method }) })), "Payment started.");
const capture = (payment: OrderPayment) => act(() => apiRequest(`/payments/${payment.id}/capture`, { method: "POST", body: "{}" }), "Payment captured.");

function redeem() {
  const code = giftCardCode(giftCard.value);
  if (code === null) {
    errorMessage.value = "A gift card code has 16 letters and digits.";
    return;
  }
  return act(async () => {
    const result = await apiRequest<{ paid: string; due: string; card_balance: string }>(`/payments/orders/${props.orderId}/gift-card`, { method: "POST", body: JSON.stringify({ code }) });
    giftCard.value = "";
    started.value = { method: "gift_card", instructions: `Paid ${result.paid} with the gift card (${result.card_balance} left on it). ${result.due === "0.00" ? "The order is paid." : `Still to pay: ${result.due}.`}` };
  }, "Gift card spent.");
}

function requestRefund(payment: OrderPayment) {
  const entry = refund[payment.id];
  if (!entry || parseAmount(entry.amount) === null) {
    errorMessage.value = "Give the refund amount (at most two decimals).";
    return;
  }
  return act(async () => {
    await apiRequest(`/payments/${payment.id}/refunds`, { method: "POST", body: JSON.stringify({ amount: entry.amount.trim(), reason: entry.reason }) });
    Object.assign(entry, { amount: "", reason: "" });
  }, "Refund recorded. Above the limit it waits for finance approval.");
}

watch(() => props.orderId, load);
onMounted(load);
</script>

<template>
  <section v-if="view" aria-labelledby="order-payments-heading">
    <h3 id="order-payments-heading">Payments</h3>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <p v-if="started?.instructions" class="sales-notice">{{ started.instructions }}</p>
    <p v-if="started?.client_secret" class="muted">A card payment was created; the shop's payment page confirms it with Stripe.</p>
    <div class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">Method</th><th scope="col">State</th><th scope="col">Paid</th><th scope="col">Refunded</th><th scope="col">Fee</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="payment in view.payments" :key="payment.id">
            <th scope="row">{{ providerLabels[payment.provider] }}<br /><span class="muted">{{ payment.reference }}</span></th>
            <td>{{ paymentStatusLabels[payment.status] }}{{ payment.failure ? ` · ${payment.failure}` : "" }}{{ payment.settled ? " · on the invoice" : "" }}</td>
            <td>{{ payment.captured }} {{ payment.currency }}</td><td>{{ payment.refunded }}</td><td>{{ payment.fee }}</td>
            <td>
              <button v-if="payment.status === 'authorized'" class="edit-button" type="button" @click="capture(payment)">Capture now</button>
              <form v-if="(refundableMinor(payment) ?? 0) > 0 && refund[payment.id]" class="finance-inline-form" :aria-label="`Refund ${payment.reference}`" @submit.prevent="requestRefund(payment)">
                <label class="sr-only" :for="`refund-amount-${payment.id}`">Refund amount</label><input :id="`refund-amount-${payment.id}`" v-model="refund[payment.id].amount" inputmode="decimal" size="7" :placeholder="formatMinor(refundableMinor(payment) ?? 0)" />
                <label class="sr-only" :for="`refund-reason-${payment.id}`">Reason</label><input :id="`refund-reason-${payment.id}`" v-model="refund[payment.id].reason" required maxlength="500" placeholder="Reason" />
                <button class="edit-button" type="submit">{{ payment.provider === "gift_card" ? "Back to the card" : "Refund" }}</button>
              </form>
            </td>
          </tr>
          <tr v-for="item in view.payments.flatMap((payment) => payment.refunds)" :key="`refund-${item.id}`" class="muted"><td colspan="6">Refund {{ item.amount }} {{ item.currency }} · {{ item.status.replace("_", " ") }} · {{ item.reason }} · asked by {{ item.requested_by }}{{ item.decided_by ? `, decided by ${item.decided_by}` : "" }}</td></tr>
          <tr v-if="view.payments.length === 0"><td colspan="6" class="muted">No payments yet.</td></tr>
        </tbody>
      </table>
    </div>
    <p v-for="dispute in view.disputes" :key="dispute.id" class="error">Chargeback {{ dispute.amount }} ({{ dispute.reason }}): {{ dispute.status.replace("_", " ") }}</p>
    <form v-if="props.open && giftCards" class="finance-inline-form" aria-label="Pay with a gift card" @submit.prevent="redeem">
      <label for="order-gift-card">Gift card code</label>
      <input id="order-gift-card" v-model="giftCard" autocomplete="off" spellcheck="false" maxlength="24" placeholder="ABCD-EFGH-JKMN-PQRS" />
      <button class="edit-button" type="submit">Pay with gift card</button>
    </form>
    <div v-if="props.open && view.methods.length" class="construction-actions">
      <button v-for="method in view.methods" :key="method" class="edit-button" type="button" @click="start(method)">{{ method === "card" ? "Create card payment" : method === "bank_transfer" ? "Ask for a bank transfer" : "Cash on delivery" }}</button>
    </div>
  </section>
</template>
