<script setup lang="ts">
import { onMounted, ref } from "vue";
import { errorText } from "../lib/api";
import { loadModules } from "../lib/modules";
import { loadProfiles, planSummary, previewProfile, switchProfile, type BusinessProfile } from "../lib/profiles";

/**
 * Settings → Business profiles. Each profile switches the modules and settings a type of business needs; several can
 * be on at once. Every switch is previewed first, and the API decides what actually changes.
 */
const emit = defineEmits<{ changed: [] }>();

const profiles = ref<BusinessProfile[]>([]);
const pending = ref<{ profile: BusinessProfile; active: boolean; lines: string[] } | null>(null);
const busyKey = ref<string | null>(null);
const errorMessage = ref("");
const savedMessage = ref("");
const isLoading = ref(true);

async function load() {
  try {
    profiles.value = await loadProfiles();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the business profiles.");
  } finally {
    isLoading.value = false;
  }
}

async function ask(profile: BusinessProfile) {
  busyKey.value = profile.key;
  errorMessage.value = "";
  savedMessage.value = "";
  try {
    const active = !profile.active;
    pending.value = { profile, active, lines: planSummary(await previewProfile(profile.key, active)) };
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to preview the change.");
  } finally {
    busyKey.value = null;
  }
}

async function confirm() {
  const change = pending.value;
  if (!change) return;
  busyKey.value = change.profile.key;
  errorMessage.value = "";
  try {
    await switchProfile(change.profile.key, change.active);
    pending.value = null;
    await Promise.all([load(), loadModules()]);
    savedMessage.value = `${change.profile.label} switched ${change.active ? "on" : "off"}.`;
    emit("changed");
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to switch the business profile.");
  } finally {
    busyKey.value = null;
  }
}

onMounted(load);
</script>

<template>
  <section class="settings-card" aria-labelledby="profiles-heading">
    <div class="settings-card-heading">
      <div>
        <p class="card-kicker">Business profiles</p>
        <h2 id="profiles-heading">Type of business</h2>
      </div>
    </div>
    <p class="muted">A profile turns on the modules and settings a type of business needs. Several can be on at once. Switching one off turns off only the modules it turned on that nothing else still needs; settings you changed yourself are never overwritten, and no data is deleted.</p>
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="savedMessage" class="success" role="status">{{ savedMessage }}</p>
    <p v-if="isLoading" class="muted">Loading business profiles...</p>

    <div v-else class="business-profiles">
      <article v-for="profile in profiles" :key="profile.key" class="business-profile" :class="{ active: profile.active }">
        <div>
          <h3>{{ profile.label }} <span v-if="profile.active" class="status-pill">On</span></h3>
          <p class="muted">{{ profile.description }}</p>
          <p v-if="profile.active && profile.updated_by" class="muted">Switched on by {{ profile.updated_by }} · {{ profile.updated_at?.slice(0, 10) }}</p>
        </div>
        <button class="edit-button" :class="{ 'danger-button': profile.active }" type="button" :disabled="busyKey !== null" :aria-label="`${profile.active ? 'Switch off' : 'Switch on'} ${profile.label}`" @click="ask(profile)">
          {{ profile.active ? "Switch off" : "Switch on" }}
        </button>
        <div v-if="pending?.profile.key === profile.key" class="business-profile-confirm" role="region" :aria-label="`Changes when switching ${profile.label} ${pending.active ? 'on' : 'off'}`">
          <ul class="detail-list">
            <li v-for="line in pending.lines" :key="line">{{ line }}</li>
          </ul>
          <div class="construction-actions">
            <button class="edit-button" type="button" :disabled="busyKey !== null" @click="confirm">{{ pending.active ? "Switch on" : "Switch off" }}</button>
            <button class="edit-button" type="button" :disabled="busyKey !== null" @click="pending = null">Cancel</button>
          </div>
        </div>
      </article>
    </div>
  </section>
</template>
