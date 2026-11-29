<script setup lang="ts">
import { onMounted, reactive, ref, watch } from "vue";
import { apiRequest, errorText } from "../lib/api";
import { deliveryState, parseOrigins, type Integration, type OutboxEntry, type SyncLogEntry } from "../lib/integration";

/**
 * How one channel connects to the outside: storefront API keys, the connector signing secret, allowed browser
 * origins, webhook endpoints with their deliveries, and the sync log. Keys and secrets are shown once.
 */
const props = defineProps<{ channelId: number; channelName: string }>();
const emit = defineEmits<{ close: [] }>();

const integration = ref<Integration | null>(null);
const outbox = ref<OutboxEntry[]>([]);
const log = ref<SyncLogEntry[]>([]);
const revealed = ref<{ label: string; value: string } | null>(null);
const errorMessage = ref("");
const notice = ref("");
const keyLabel = ref("");
const origins = ref("");
const endpoint = reactive({ url: "", events: [] as string[] });

const base = () => `/ecommerce/channels/${props.channelId}`;

async function load() {
  try {
    [integration.value, outbox.value, log.value] = await Promise.all([
      apiRequest<Integration>(`${base()}/integration`), apiRequest<OutboxEntry[]>(`${base()}/outbox`), apiRequest<SyncLogEntry[]>(`${base()}/sync-log`),
    ]);
    origins.value = integration.value.allowed_origins.join("\n");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the integration settings.");
  }
}

async function act(action: () => Promise<{ key?: string; secret?: string } | unknown>, done: string, label = "") {
  errorMessage.value = "";
  notice.value = "";
  revealed.value = null;
  try {
    const result = (await action()) as { key?: string; secret?: string } | undefined;
    const value = result?.key ?? result?.secret;
    if (value) revealed.value = { label, value };
    notice.value = done;
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  }
}

const createKey = () => act(() => apiRequest(`${base()}/api-keys`, { method: "POST", body: JSON.stringify({ label: keyLabel.value }) }), "API key created.", "Storefront API key (X-Api-Key)");
const revokeKey = (id: number) => window.confirm("Revoke this key? Storefronts using it stop working at once.") && act(() => apiRequest(`${base()}/api-keys/${id}`, { method: "DELETE" }), "Key revoked.");
const rotateConnector = () => window.confirm("Create a new connector secret? The previous one stops working at once.") && act(() => apiRequest(`${base()}/connector-secret`, { method: "POST", body: "{}" }), "Connector secret created.", "Connector signing secret");
const saveOrigins = () => act(() => apiRequest(`${base()}/origins`, { method: "PUT", body: JSON.stringify({ origins: parseOrigins(origins.value) }) }), "Origins saved.");
const addEndpoint = () => act(async () => {
  const result = await apiRequest(`${base()}/endpoints`, { method: "POST", body: JSON.stringify(endpoint) });
  Object.assign(endpoint, { url: "", events: [] });
  return result;
}, "Endpoint added.", "Webhook signing secret");
const toggleEndpoint = (item: Integration["endpoints"][number]) => act(() => apiRequest(`${base()}/endpoints/${item.id}`, { method: "PUT", body: JSON.stringify({ url: item.url, events: item.events, active: !item.active }) }), item.active ? "Endpoint paused." : "Endpoint resumed.");
const rotateEndpoint = (id: number) => act(() => apiRequest(`${base()}/endpoints/${id}/secret`, { method: "POST", body: "{}" }), "New signing secret created.", "Webhook signing secret");
const removeEndpoint = (id: number) => window.confirm("Remove this endpoint and its undelivered messages?") && act(() => apiRequest(`${base()}/endpoints/${id}`, { method: "DELETE" }), "Endpoint removed.");
const retry = (id: number) => act(() => apiRequest(`${base()}/outbox/${id}/retry`, { method: "POST", body: "{}" }), "The message is sent again on the next run.");
const sync = () => act(() => apiRequest(`${base()}/sync`, { method: "POST", body: "{}" }), "Full stock and prices queued for the endpoints.");

watch(() => props.channelId, load);
onMounted(load);
</script>

<template>
  <section class="construction-section" aria-labelledby="integration-heading">
    <h2 id="integration-heading">Integration of {{ props.channelName }}</h2>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>
    <div v-if="revealed" class="sales-notice" role="status">
      <p><strong>{{ revealed.label }}</strong> — copy it now; it is not shown again.</p>
      <code class="integration-secret">{{ revealed.value }}</code>
    </div>
    <template v-if="integration">
      <h3>Storefront API keys</h3>
      <ul class="detail-list">
        <li v-for="key in integration.api_keys" :key="key.id">{{ key.label }} <span class="muted">ck_{{ key.prefix }}_… · {{ key.revoked_at ? `revoked ${key.revoked_at.slice(0, 10)}` : key.last_used_at ? `last used ${key.last_used_at.slice(0, 16).replace("T", " ")}` : "not used yet" }}</span>
          <button v-if="!key.revoked_at" class="edit-button danger-button" type="button" @click="revokeKey(key.id)">Revoke</button></li>
      </ul>
      <form class="finance-inline-form construction-form" aria-label="Create API key" @submit.prevent="createKey">
        <div><label for="key-label">For</label><input id="key-label" v-model="keyLabel" required maxlength="80" placeholder="Main storefront" /></div>
        <button class="edit-button" type="submit">Create key</button>
      </form>
      <h3>Browser origins (CORS)</h3>
      <form class="construction-stack" aria-label="Allowed origins" @submit.prevent="saveOrigins">
        <label for="origins">One per line, for example https://shop.example.com</label>
        <textarea id="origins" v-model="origins" rows="3" />
        <div class="construction-actions"><button class="edit-button" type="submit">Save origins</button></div>
      </form>
      <h3>Connector</h3>
      <p class="muted">Platforms post orders to <code>{{ integration.connector_url }}</code> and cancellations to <code>…/cancellations</code>, signed with <code>X-Crm-Signature: t=&lt;unix time&gt;,v1=&lt;HMAC-SHA256 of "time.body"&gt;</code>.</p>
      <p>{{ integration.connector_secret_hint ? `Secret ending in …${integration.connector_secret_hint}` : "No secret yet: the connector refuses every call." }} <button class="edit-button" type="button" @click="rotateConnector">{{ integration.connector_secret_hint ? "Replace secret" : "Create secret" }}</button></p>
      <h3>Webhook endpoints</h3>
      <ul class="detail-list">
        <li v-for="item in integration.endpoints" :key="item.id">{{ item.url }} <span class="muted">{{ item.events.join(", ") }} · secret …{{ item.secret_hint }}{{ item.active ? "" : " · paused" }}</span>
          <button class="edit-button" type="button" @click="toggleEndpoint(item)">{{ item.active ? "Pause" : "Resume" }}</button>
          <button class="edit-button" type="button" @click="rotateEndpoint(item.id)">New secret</button>
          <button class="edit-button danger-button" type="button" @click="removeEndpoint(item.id)">Remove</button></li>
      </ul>
      <form class="construction-stack" aria-label="Add webhook endpoint" @submit.prevent="addEndpoint">
        <div class="finance-inline-form construction-form"><div class="construction-wide"><label for="endpoint-url">https:// address</label><input id="endpoint-url" v-model="endpoint.url" type="url" required maxlength="500" /></div></div>
        <fieldset class="dms-fieldset"><legend>Events</legend><label v-for="event in integration.events" :key="event" class="construction-check"><input v-model="endpoint.events" type="checkbox" :value="event" /> {{ event }}</label></fieldset>
        <div class="construction-actions"><button class="edit-button" type="submit" :disabled="endpoint.events.length === 0">Add endpoint</button><button class="edit-button" type="button" @click="sync">Send full stock and prices</button></div>
      </form>
      <h3>Deliveries</h3>
      <div class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Event</th><th scope="col">Created</th><th scope="col">State</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="entry in outbox" :key="entry.id"><th scope="row">{{ entry.event }}</th><td>{{ entry.created_at.slice(0, 16).replace("T", " ") }}</td><td :title="entry.last_error ?? ''">{{ deliveryState(entry) }}</td>
              <td><button v-if="entry.status === 'dead' || entry.status === 'failed'" class="edit-button" type="button" @click="retry(entry.id)">Send again</button></td></tr>
            <tr v-if="outbox.length === 0"><td colspan="4" class="muted">Nothing sent yet.</td></tr>
          </tbody>
        </table>
      </div>
      <h3>Sync log</h3>
      <ol class="detail-list"><li v-for="entry in log" :key="entry.id" :class="{ error: entry.status !== 'ok' }">{{ entry.created_at.slice(0, 16).replace("T", " ") }} · {{ entry.direction === "in" ? "received" : "sent" }} {{ entry.kind }} · {{ entry.status }} · {{ entry.message }}{{ entry.reference ? ` (${entry.reference})` : "" }}</li></ol>
    </template>
    <button class="edit-button" type="button" @click="emit('close')">Close</button>
  </section>
</template>
