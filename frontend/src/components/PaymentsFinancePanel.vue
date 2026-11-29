<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { isAdminToken } from "../lib/session";
import type { Payout, Refund } from "../lib/payments";

/** Finance side of online payments: refunds waiting for approval, payouts and their bank match, Stripe set-up. */
const isAdmin = isAdminToken(localStorage.getItem("crm_token"));
const refunds = ref<Refund[]>([]);
const payouts = ref<Payout[]>([]);
type PaymentsConfig = { methods: string[]; webhook_path: string; stripe: { publishable_key: string; secret_key_hint: string; webhook_secret_hint: string; live: boolean; updated_at: string; updated_by: string } | null };
const config = ref<PaymentsConfig | null>(null);
const stripe = reactive({ publishable_key: "", secret_key: "", webhook_secret: "" });
const matchLine = reactive<Record<number, string>>({});
const errorMessage = ref("");
const notice = ref("");

async function load() {
  try {
    [refunds.value, payouts.value, config.value] = await Promise.all([apiRequest<Refund[]>("/payments/refunds?status=pending_approval"), apiRequest<Payout[]>("/payments/payouts"), apiRequest<PaymentsConfig>("/payments/config")]);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load payments.");
  }
}

async function act(action: () => Promise<unknown>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

const decide = (refund: Refund, approve: boolean) => act(() => apiRequest(`/payments/refunds/${refund.id}/${approve ? "approve" : "reject"}`, { method: "POST", body: "{}" }), approve ? "Refund approved and paid out." : "Refund rejected.");
const match = (payout: Payout) => act(() => apiRequest(`/payments/payouts/${payout.id}/match`, { method: "POST", body: JSON.stringify({ bank_line_id: Number(matchLine[payout.id]) }) }), "Payout matched.");
const autoMatch = () => act(() => apiRequest("/payments/payouts/auto-match", { method: "POST", body: "{}" }), "Payouts with exactly one fitting bank line were matched.");
const saveStripe = () => act(async () => {
  await apiRequest("/payments/config/stripe", { method: "PUT", body: JSON.stringify(stripe) });
  Object.assign(stripe, { publishable_key: "", secret_key: "", webhook_secret: "" });
}, "Stripe keys saved.");

onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="payments-finance-heading">
    <h2 id="payments-finance-heading">Online payments</h2>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <h3>Refunds waiting for approval</h3>
    <ul class="detail-list">
      <li v-for="refund in refunds" :key="refund.id">Order {{ refund.external_order_id }}: {{ refund.amount }} {{ refund.currency }} · {{ refund.reason }} · asked by {{ refund.requested_by }}
        <button class="edit-button" type="button" @click="decide(refund, true)">Approve</button><button class="edit-button danger-button" type="button" @click="decide(refund, false)">Reject</button></li>
      <li v-if="refunds.length === 0" class="muted">None.</li>
    </ul>
    <h3>Payouts</h3>
    <div class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">Payout</th><th scope="col">Arrival</th><th scope="col">Amount</th><th scope="col">Charges</th><th scope="col">Refunds</th><th scope="col">Chargebacks</th><th scope="col">Fees</th><th scope="col">Bank</th></tr></thead>
        <tbody>
          <tr v-for="payout in payouts" :key="payout.id">
            <th scope="row">{{ payout.reference }}</th><td>{{ payout.arrival_date }}</td><td>{{ payout.amount }} {{ payout.currency }}</td><td>{{ payout.charges }}</td><td>{{ payout.refunds }}</td><td>{{ payout.chargebacks }}</td><td>{{ payout.fees }}</td>
            <td><template v-if="payout.matched">Matched (line {{ payout.bank_line_id }})</template>
              <form v-else class="finance-inline-form" :aria-label="`Match ${payout.reference}`" @submit.prevent="match(payout)"><label class="sr-only" :for="`payout-line-${payout.id}`">Bank statement line id</label><input :id="`payout-line-${payout.id}`" v-model="matchLine[payout.id]" inputmode="numeric" size="6" placeholder="Line id" /><button class="edit-button" type="submit">Match</button></form></td>
          </tr>
          <tr v-if="payouts.length === 0"><td colspan="8" class="muted">No payouts yet.</td></tr>
        </tbody>
      </table>
    </div>
    <button class="edit-button" type="button" @click="autoMatch">Match payouts automatically</button>
    <h3>Stripe</h3>
    <p v-if="config?.stripe">{{ config.stripe.live ? "Live" : "Test" }} keys · secret …{{ config.stripe.secret_key_hint }} · webhook secret …{{ config.stripe.webhook_secret_hint }} · set by {{ config.stripe.updated_by }} on {{ config.stripe.updated_at.slice(0, 10) }}</p>
    <p v-else class="muted">Not set up: storefronts offer {{ config?.methods.join(", ") || "no online payment" }}.</p>
    <p class="muted">Webhook address for the Stripe dashboard: <code>https://&lt;this server&gt;{{ config?.webhook_path }}</code> (events payment_intent.*, charge.refunded, charge.dispute.*, payout.paid).</p>
    <form v-if="isAdmin" class="finance-inline-form construction-form" aria-label="Stripe keys" @submit.prevent="saveStripe">
      <div><label for="stripe-publishable">Publishable key</label><input id="stripe-publishable" v-model="stripe.publishable_key" required autocomplete="off" /></div>
      <div><label for="stripe-secret">Secret or restricted key</label><input id="stripe-secret" v-model="stripe.secret_key" type="password" required autocomplete="off" /></div>
      <div><label for="stripe-webhook">Webhook signing secret</label><input id="stripe-webhook" v-model="stripe.webhook_secret" type="password" required autocomplete="off" /></div>
      <button class="edit-button" type="submit">Save keys</button>
    </form>
  </section>
</template>
