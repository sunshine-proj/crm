<script setup lang="ts">
import { onMounted, ref } from "vue";
import { apiRequest, apiUpload, errorText, previewFile } from "../lib/api";
import type { SiteFile } from "../lib/drawings";

/** Photos of a diary entry or punch item; the phone's position is added only when the user ticks the box. */
const props = defineProps<{ projectId: number; subjectType: "diary" | "punch_item"; subjectId: number; canAdd: boolean }>();
const photos = ref<SiteFile[]>([]);
const caption = ref("");
const withLocation = ref(false);
const errorMessage = ref("");
const isSaving = ref(false);

async function load() {
  photos.value = await apiRequest<SiteFile[]>(`/construction/projects/${props.projectId}/photos?subject_type=${props.subjectType}&subject_id=${props.subjectId}`).catch(() => []);
}

function position(): Promise<GeolocationPosition | null> {
  return new Promise((resolve) => {
    if (!withLocation.value || !navigator.geolocation) return resolve(null);
    navigator.geolocation.getCurrentPosition(resolve, () => resolve(null), { timeout: 8000 });
  });
}

async function upload(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  isSaving.value = true;
  errorMessage.value = "";
  try {
    const form = new FormData();
    form.append("file", file);
    form.append("subject_type", props.subjectType);
    form.append("subject_id", String(props.subjectId));
    form.append("caption", caption.value);
    const taken = new Date(file.lastModified || Date.now());
    form.append("taken_at", new Date(taken.getTime() - taken.getTimezoneOffset() * 60000).toISOString().slice(0, 16));
    const located = await position();
    if (located) {
      form.append("latitude", located.coords.latitude.toFixed(6));
      form.append("longitude", located.coords.longitude.toFixed(6));
    }
    await apiUpload(`/construction/projects/${props.projectId}/photos`, form, "Unable to upload the photo.");
    caption.value = "";
    input.value = "";
    await load();
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to upload the photo.");
  } finally {
    isSaving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="construction-photos">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <ul v-if="photos.length" class="detail-list">
      <li v-for="photo in photos" :key="photo.id"><button class="construction-link" type="button" @click="previewFile(photo.download_path)">{{ photo.caption ?? photo.original_name }}</button> <span class="muted">{{ photo.taken_at?.replace("T", " ") }} · {{ photo.uploaded_by }}<template v-if="photo.latitude"> · {{ photo.latitude }}, {{ photo.longitude }}</template></span></li>
    </ul>
    <div v-if="canAdd" class="construction-cell-form">
      <label class="sr-only" :for="`cap-${subjectType}-${subjectId}`">Caption</label><input :id="`cap-${subjectType}-${subjectId}`" v-model="caption" maxlength="255" placeholder="Caption" />
      <label class="construction-check"><input v-model="withLocation" type="checkbox" /> Add my location</label>
      <label class="edit-button" :for="`photo-${subjectType}-${subjectId}`">{{ isSaving ? "Uploading…" : "Add photo" }}</label>
      <input :id="`photo-${subjectType}-${subjectId}`" class="sr-only" type="file" accept="image/jpeg,image/png" capture="environment" :disabled="isSaving" @change="upload" />
    </div>
  </div>
</template>
