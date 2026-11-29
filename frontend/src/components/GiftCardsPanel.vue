<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { parseAmount } from "../lib/construction";
import { giftCardCode, giftCardStatusLabels, giftCardTransactionLabels, type GiftCard, type GiftCardLiability, type GiftCardStatus } from "../lib/payments";

/**
 * Gift cards: customer service finds a card (by its last four characters or its full code), blocks it and gives a new
 * code; finance sells cards by hand, cancels them, changes their expiry and checks the liability against the ledger.
 * A code is shown only once, right after it was made.
 */
const props = defineProps<{ isFinance: boolean }>();

const cards = ref<GiftCard[]>([]);
const selected = ref<GiftCard | null>(null);
const liability = ref<GiftCardLiability | null>(null);
const shownCode = ref<{ last4: string; code: string } | null>(null);
const filters = reactive({ status: "" as GiftCardStatus | "", last4: "" });
const lookup = ref("");
const issue = reactive({ value: "", currency: "EUR", expires_on: "", reference: "" });
const change = reactive({ expires_on: "", reason: "" });
const errorMessage = ref("");
const notice = ref("");

async function load() {
  try {
    const query = new URLSearchParams();
    if (filters.status) query.set("status", filters.status);
    if (filters.last4.trim()) query.set("last4", filters.last4.trim());
    cards.value = await apiRequest<GiftCard[]>(`/payments/gift-cards?${query}`);
    if (props.isFinance) liability.value = await apiRequest<GiftCardLiability>(`/payments/gift-cards/liability?currency=${encodeURIComponent(issue.currency || "EUR")}`);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the gift cards.");
  }
}

async function act(action: () => Promise<GiftCard | void>, done: string) {
  errorMessage.value = "";
  notice.value = "";
  try {
    const card = await action();
    if (card) {
      selected.value = card;
      change.expires_on = card.expires_on ?? "";
      if (card.code) shownCode.value = { last4: card.last4, code: card.code };
    }
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

const open = (card: GiftCard) => act(() => apiRequest<GiftCard>(`/payments/gift-cards/${card.id}`), "");

function find() {
  const code = giftCardCode(lookup.value);
  if (code === null) {
    errorMessage.value = "A gift card code has 16 letters and digits.";
    return;
  }
  return act(async () => {
    const card = await apiRequest<GiftCard>("/payments/gift-cards/lookup", { method: "POST", body: JSON.stringify({ code }) });
    lookup.value = "";
    return card;
  }, "Card found.");
}

function sell() {
  if (parseAmount(issue.value) === null) {
    errorMessage.value = "Give the value (at most two decimals).";
    return;
  }
  return act(async () => {
    shownCode.value = null;
    const card = await apiRequest<GiftCard>("/payments/gift-cards", { method: "POST", body: JSON.stringify({ value: issue.value.trim(), currency: issue.currency.trim().toUpperCase(), expires_on: issue.expires_on || null, reference: issue.reference.trim() || null }) });
    Object.assign(issue, { value: "", expires_on: "", reference: "" });
    return card;
  }, "Gift card sold; hand the code to the customer now, it is not shown again.");
}

const block = (card: GiftCard, blocked: boolean) => act(() => apiRequest<GiftCard>(`/payments/gift-cards/${card.id}/block`, { method: "POST", body: JSON.stringify({ blocked }) }), blocked ? "Card blocked." : "Card unblocked.");
const newCode = (card: GiftCard) => act(() => apiRequest<GiftCard>(`/payments/gift-cards/${card.id}/new-code`, { method: "POST", body: "{}" }), "New code made; the old one no longer works.");
const saveExpiry = (card: GiftCard) => act(() => apiRequest<GiftCard>(`/payments/gift-cards/${card.id}/expiry`, { method: "PUT", body: JSON.stringify({ expires_on: change.expires_on || null }) }), "Expiry date saved.");
const cancel = (card: GiftCard) => act(async () => {
  const done = await apiRequest<GiftCard>(`/payments/gift-cards/${card.id}/void`, { method: "POST", body: JSON.stringify({ reason: change.reason }) });
  change.reason = "";
  return done;
}, card.origin === "order" ? "Card cancelled. Refund the order's payment and credit its invoice." : "Card cancelled and paid back from cash.");

onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="gift-cards-heading">
    <h2 id="gift-cards-heading">Gift cards</h2>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <p v-if="shownCode" class="sales-notice" role="status">Code of card …{{ shownCode.last4 }}: <strong><code>{{ shownCode.code }}</code></strong>. It is shown only now.</p>

    <form class="finance-inline-form" aria-label="Find a gift card by code" @submit.prevent="find">
      <label for="gift-card-lookup">Code</label><input id="gift-card-lookup" v-model="lookup" autocomplete="off" spellcheck="false" maxlength="24" placeholder="ABCD-EFGH-JKMN-PQRS" />
      <button class="edit-button" type="submit">Find</button>
    </form>
    <form class="finance-inline-form" aria-label="Filter gift cards" @submit.prevent="load">
      <label for="gift-card-last4">Ends with</label><input id="gift-card-last4" v-model="filters.last4" maxlength="4" size="5" />
      <label for="gift-card-status">State</label>
      <select id="gift-card-status" v-model="filters.status"><option value="">Any</option><option v-for="(label, key) in giftCardStatusLabels" :key="key" :value="key">{{ label }}</option></select>
      <button class="edit-button" type="submit">Show</button>
    </form>

    <div class="finance-table-wrap">
      <table class="finance-table">
        <thead><tr><th scope="col">Card</th><th scope="col">Value</th><th scope="col">Balance</th><th scope="col">State</th><th scope="col">Expires</th><th scope="col">Sold</th></tr></thead>
        <tbody>
          <tr v-for="card in cards" :key="card.id">
            <th scope="row"><button class="edit-button" type="button" @click="open(card)">…{{ card.last4 }}</button></th>
            <td>{{ card.value }} {{ card.currency }}</td><td>{{ card.balance }}</td><td>{{ giftCardStatusLabels[card.status] }}</td><td>{{ card.expires_on ?? "Never" }}</td>
            <td>{{ card.origin === "order" ? `Order ${card.external_order_id}` : `By hand${card.reference ? ` (${card.reference})` : ""}` }}</td>
          </tr>
          <tr v-if="cards.length === 0"><td colspan="6" class="muted">No gift cards.</td></tr>
        </tbody>
      </table>
    </div>

    <section v-if="selected" aria-labelledby="gift-card-detail-heading">
      <h3 id="gift-card-detail-heading">Card …{{ selected.last4 }}: {{ selected.balance }} of {{ selected.value }} {{ selected.currency }} · {{ giftCardStatusLabels[selected.status] }}</h3>
      <ul class="detail-list">
        <li v-for="entry in selected.transactions ?? []" :key="entry.id">{{ entry.created_at.slice(0, 10) }} · {{ giftCardTransactionLabels[entry.type] }} {{ entry.amount }} → {{ entry.balance_after }} · {{ entry.note }} · {{ entry.actor }}</li>
      </ul>
      <div v-if="selected.status === 'active' || selected.status === 'disabled'" class="construction-actions">
        <button class="edit-button" type="button" @click="block(selected, selected.status === 'active')">{{ selected.status === "active" ? "Block" : "Unblock" }}</button>
        <button class="edit-button" type="button" @click="newCode(selected)">New code for a lost one</button>
      </div>
      <template v-if="props.isFinance && (selected.status === 'active' || selected.status === 'disabled')">
        <form class="finance-inline-form" aria-label="Expiry date" @submit.prevent="saveExpiry(selected)">
          <label for="gift-card-expiry">Expires on (empty: never)</label><input id="gift-card-expiry" v-model="change.expires_on" type="date" />
          <button class="edit-button" type="submit">Save date</button>
        </form>
        <form class="finance-inline-form" aria-label="Cancel the card" @submit.prevent="cancel(selected)">
          <label for="gift-card-void-reason">Reason</label><input id="gift-card-void-reason" v-model="change.reason" required maxlength="200" />
          <button class="edit-button danger-button" type="submit">Cancel card</button>
        </form>
      </template>
    </section>

    <template v-if="props.isFinance">
      <h3>Sell a card by hand</h3>
      <form class="finance-inline-form construction-form" aria-label="Sell a gift card" @submit.prevent="sell">
        <div><label for="gift-card-value">Value</label><input id="gift-card-value" v-model="issue.value" inputmode="decimal" required size="8" /></div>
        <div><label for="gift-card-currency">Currency</label><input id="gift-card-currency" v-model="issue.currency" required maxlength="3" size="4" /></div>
        <div><label for="gift-card-expires">Expires on (optional)</label><input id="gift-card-expires" v-model="issue.expires_on" type="date" /></div>
        <div><label for="gift-card-reference">Reference</label><input id="gift-card-reference" v-model="issue.reference" maxlength="120" placeholder="Receipt or transfer" /></div>
        <button class="edit-button" type="submit">Sell card (paid in cash)</button>
      </form>
      <template v-if="liability">
        <h3>Liability ({{ liability.currency }})</h3>
        <ul class="detail-list">
          <li>Owed on {{ liability.cards_with_balance }} card(s): {{ liability.outstanding }}</li>
          <li>Sold in orders not invoiced yet: {{ liability.sold_not_invoiced }} · cancelled, credit note still to make: {{ liability.cancelled_not_credited }} · spent, invoice not settled yet: {{ liability.spent_not_settled }}</li>
          <li>Expected in the ledger: {{ liability.expected_ledger }} · in the ledger: {{ liability.ledger ?? "accounting off or account not mapped" }}<template v-if="liability.difference !== null"> · difference: <strong :class="{ error: liability.difference !== '0.00' }">{{ liability.difference }}</strong></template></li>
        </ul>
      </template>
    </template>
  </section>
</template>
