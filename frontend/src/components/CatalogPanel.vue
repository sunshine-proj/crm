<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { apiRequest, apiUpload, downloadFile, errorText } from "../lib/api";
import { parseAmount } from "../lib/construction";
import { attributeLabel, kindLabels, parseValues, positiveWhole, variantMatrix, type CatalogItem, type CatalogProduct, type Category, type ProductKind } from "../lib/catalog";

/**
 * Catalog for e-commerce managers: categories, catalog items with their variants (built as a matrix of attribute
 * values), shipping and customs data per product, bundles, pictures, and CSV import and export. Prices on channels
 * are set under Channels; stock comes from Inventory.
 */
const categories = ref<Category[]>([]);
const items = ref<CatalogItem[]>([]);
const products = ref<{ id: number; sku: string; name: string; kind?: ProductKind }[]>([]);
const selected = ref<CatalogItem | null>(null);
const errorMessage = ref("");
const notice = ref("");
const isSaving = ref(false);

const categoryForm = reactive({ code: "", name: "", parent_id: "" });
const blankItem = () => ({ code: "", name: "", description: "", category_id: "", attributes: "", active: true });
const itemForm = reactive(blankItem());
const editingItem = ref<number | null>(null);
const matrix = reactive<{ prefix: string; currency: string; unit_price: string; values: Record<string, string> }>({ prefix: "", currency: "EUR", unit_price: "", values: {} });
const productForm = reactive({ id: 0, kind: "physical" as ProductKind, barcode: "", weight_grams: "", length_mm: "", width_mm: "", height_mm: "", hs_code: "", origin_country: "" });
const editingProduct = ref<CatalogProduct | null>(null);
const components = ref<{ product_id: string; quantity: string }[]>([]);
const picture = reactive({ alt_text: "", file: null as File | null });
const pictureUrls = reactive<Record<number, string>>({});
const csvReport = ref<{ created: number; updated: number; errors: string[]; dry_run: boolean } | null>(null);
const csvText = ref("");

const preview = computed(() => {
  const item = selected.value;
  if (!item || item.attributes.length === 0) return null;
  const values: Record<string, string[]> = {};
  for (const name of item.attributes) values[name] = parseValues(matrix.values[name] ?? "");
  return variantMatrix(matrix.prefix, values, item.variants.map((variant) => variant.attributes));
});

async function run(action: () => Promise<unknown>, done: string) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    await action();
    notice.value = done;
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to save.");
  } finally {
    isSaving.value = false;
  }
}

async function load() {
  try {
    [categories.value, items.value, products.value] = await Promise.all([
      apiRequest<Category[]>("/ecommerce/catalog/categories"),
      apiRequest<CatalogItem[]>("/ecommerce/catalog/items"),
      apiRequest<{ id: number; sku: string; name: string; kind?: ProductKind }[]>("/products"),
    ]);
    if (selected.value) await openItem(selected.value.id);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the catalog.");
  }
}

function saveCategory() {
  return run(async () => {
    await apiRequest("/ecommerce/catalog/categories", { method: "POST", body: JSON.stringify({ code: categoryForm.code, name: categoryForm.name, parent_id: categoryForm.parent_id ? Number(categoryForm.parent_id) : null }) });
    Object.assign(categoryForm, { code: "", name: "", parent_id: "" });
    await load();
  }, "Category added.");
}

function editItem(item: CatalogItem | null) {
  editingItem.value = item?.id ?? null;
  Object.assign(itemForm, item ? { code: item.code, name: item.name, description: item.description, category_id: item.category ? String(item.category.id) : "", attributes: item.attributes.join(", "), active: item.active } : blankItem());
}

function saveItem() {
  const id = editingItem.value;
  const body = JSON.stringify({ ...itemForm, category_id: itemForm.category_id ? Number(itemForm.category_id) : null, attributes: parseValues(itemForm.attributes).map((name) => name.toLowerCase()) });
  return run(async () => {
    const item = await apiRequest<CatalogItem>(id ? `/ecommerce/catalog/items/${id}` : "/ecommerce/catalog/items", { method: id ? "PUT" : "POST", body });
    editItem(null);
    await load();
    await openItem(item.id);
  }, id ? "Catalog item saved." : "Catalog item added.");
}

async function openItem(id: number) {
  try {
    selected.value = await apiRequest<CatalogItem>(`/ecommerce/catalog/items/${id}`);
    matrix.prefix = matrix.prefix || selected.value.code.toUpperCase();
    for (const name of selected.value.attributes) matrix.values[name] ??= "";
    editingProduct.value = null;
    await loadPictures(selected.value);
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to load the catalog item.");
  }
}

function addVariants() {
  const item = selected.value;
  const built = preview.value;
  if (!item || built === null || typeof built === "string") return;
  if (parseAmount(matrix.unit_price) === null) {
    errorMessage.value = "Give the price of the new variants (at most two decimals).";
    return;
  }
  const variants = built.map((variant) => ({ ...variant, currency: matrix.currency, unit_price: matrix.unit_price.trim() }));
  return run(async () => {
    selected.value = await apiRequest<CatalogItem>(`/ecommerce/catalog/items/${item.id}/variants`, { method: "POST", body: JSON.stringify({ variants }) });
    await load();
  }, `${variants.length} variant(s) added.`);
}

function editProduct(product: CatalogProduct) {
  editingProduct.value = product;
  const text = (value: number | string | null) => (value === null ? "" : String(value));
  Object.assign(productForm, { id: product.id, kind: product.kind, barcode: text(product.barcode), weight_grams: text(product.weight_grams), length_mm: text(product.length_mm), width_mm: text(product.width_mm), height_mm: text(product.height_mm), hs_code: text(product.hs_code), origin_country: text(product.origin_country) });
  components.value = product.components.map((component) => ({ product_id: String(component.product_id), quantity: String(component.quantity) }));
}

function saveProduct() {
  const measures: Record<string, number | null> = {};
  for (const key of ["weight_grams", "length_mm", "width_mm", "height_mm"] as const) {
    const value = positiveWhole(productForm[key]);
    if (value === undefined) {
      errorMessage.value = "Weight and dimensions are positive whole numbers (grams, millimetres).";
      return;
    }
    measures[key] = value;
  }
  const body = { kind: productForm.kind, barcode: productForm.barcode, hs_code: productForm.hs_code, origin_country: productForm.origin_country, ...measures };
  return run(async () => {
    editingProduct.value = await apiRequest<CatalogProduct>(`/ecommerce/catalog/products/${productForm.id}`, { method: "PUT", body: JSON.stringify(body) });
    await load();
  }, "Product data saved.");
}

function saveComponents() {
  const product = editingProduct.value;
  if (!product) return;
  const lines = components.value.filter((line) => line.product_id).map((line) => ({ product_id: Number(line.product_id), quantity: Number(line.quantity) }));
  return run(async () => {
    editingProduct.value = await apiRequest<CatalogProduct>(`/ecommerce/catalog/products/${product.id}/components`, { method: "PUT", body: JSON.stringify({ components: lines }) });
  }, "Bundle saved. Orders already placed keep the components they were sold with.");
}

async function loadPictures(item: CatalogItem) {
  for (const url of Object.values(pictureUrls)) URL.revokeObjectURL(url);
  for (const key of Object.keys(pictureUrls)) delete pictureUrls[Number(key)];
  const token = localStorage.getItem("crm_token");
  for (const image of item.images) {
    const response = await fetch(`/api/ecommerce/catalog/items/${item.id}/images/${image.id}`, { headers: token ? { Authorization: `Bearer ${token}` } : {} });
    if (response.ok) pictureUrls[image.id] = URL.createObjectURL(await response.blob());
  }
}

function uploadPicture() {
  const item = selected.value;
  if (!item || !picture.file) return;
  const form = new FormData();
  form.append("file", picture.file);
  form.append("alt_text", picture.alt_text);
  return run(async () => {
    await apiUpload(`/ecommerce/catalog/items/${item.id}/images`, form);
    Object.assign(picture, { alt_text: "", file: null });
    await openItem(item.id);
  }, "Picture added.");
}

function removePicture(imageId: number) {
  const item = selected.value;
  if (!item || !window.confirm("Remove this picture?")) return;
  return run(async () => {
    await apiRequest(`/ecommerce/catalog/items/${item.id}/images/${imageId}`, { method: "DELETE" });
    await openItem(item.id);
  }, "Picture removed.");
}

async function readCsv(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0];
  csvReport.value = null;
  csvText.value = file ? await file.text() : "";
}

async function importCsv(dryRun: boolean) {
  isSaving.value = true;
  errorMessage.value = "";
  notice.value = "";
  try {
    const token = localStorage.getItem("crm_token");
    const response = await fetch(`/api/ecommerce/catalog/import${dryRun ? "?dry_run=1" : ""}`, { method: "POST", body: csvText.value, headers: { "Content-Type": "text/csv", ...(token ? { Authorization: `Bearer ${token}` } : {}) } });
    const payload = await response.json();
    if (response.status === 422) csvReport.value = payload;
    else if (!response.ok) throw new Error(payload?.error ?? "Unable to import the file.");
    else {
      csvReport.value = payload;
      if (!dryRun) await load();
    }
  } catch (error) {
    errorMessage.value = errorText(error, "Unable to import the file.");
  } finally {
    isSaving.value = false;
  }
}

onMounted(load);
onBeforeUnmount(() => Object.values(pictureUrls).forEach((url) => URL.revokeObjectURL(url)));
</script>

<template>
  <div class="construction-stack">
    <p v-if="errorMessage" class="error" role="alert">{{ errorMessage }}</p>
    <p v-if="notice" class="sales-notice" role="status">{{ notice }}</p>

    <section class="construction-section" aria-labelledby="catalog-items-heading">
      <h2 id="catalog-items-heading">Catalog items</h2>
      <p class="muted">A catalog item is what a shop shows as one product page; each variant (for example size and colour) is a product with its own SKU, stock and price.</p>
      <div class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">Item</th><th scope="col">Category</th><th scope="col">Variants</th><th scope="col">Pictures</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="item in items" :key="item.id" :class="{ 'is-selected': selected?.id === item.id }">
              <th scope="row">{{ item.name }} <span class="muted">{{ item.code }}{{ item.active ? "" : " · inactive" }}</span></th>
              <td>{{ item.category?.path ?? "—" }}</td><td>{{ item.variants.length }}</td><td>{{ item.images.length }}</td>
              <td><button class="edit-button" type="button" @click="openItem(item.id)">Open</button><button class="edit-button" type="button" @click="editItem(item)">Edit</button></td>
            </tr>
            <tr v-if="items.length === 0"><td colspan="5" class="muted">No catalog items yet.</td></tr>
          </tbody>
        </table>
      </div>
      <form class="finance-inline-form construction-form" :aria-label="editingItem ? 'Edit catalog item' : 'Add catalog item'" @submit.prevent="saveItem">
        <div><label for="item-code">Code (shop URL)</label><input id="item-code" v-model="itemForm.code" required maxlength="64" /></div>
        <div><label for="item-name">Name</label><input id="item-name" v-model="itemForm.name" required maxlength="255" /></div>
        <div><label for="item-category">Category</label><select id="item-category" v-model="itemForm.category_id"><option value="">None</option><option v-for="category in categories" :key="category.id" :value="String(category.id)">{{ category.path }}</option></select></div>
        <div><label for="item-attributes">Variant attributes (comma-separated)</label><input id="item-attributes" v-model="itemForm.attributes" placeholder="size, colour" /></div>
        <div class="construction-wide"><label for="item-description">Description (Markdown)</label><textarea id="item-description" v-model="itemForm.description" rows="4" maxlength="20000" /></div>
        <label class="construction-check"><input v-model="itemForm.active" type="checkbox" /> Active</label>
        <button class="edit-button" type="submit" :disabled="isSaving">{{ editingItem ? "Save item" : "Add item" }}</button>
        <button v-if="editingItem" class="edit-button" type="button" @click="editItem(null)">Cancel</button>
      </form>
    </section>

    <section v-if="selected" class="construction-section" aria-labelledby="item-heading">
      <h2 id="item-heading">{{ selected.name }} <span class="muted">· {{ selected.attributes.length ? selected.attributes.join(", ") : "no attributes" }}</span></h2>
      <div class="finance-table-wrap">
        <table class="finance-table">
          <thead><tr><th scope="col">SKU</th><th v-if="selected.attributes.length" scope="col">Variant</th><th scope="col">Kind</th><th scope="col">Price</th><th scope="col">Barcode</th><th scope="col">Weight</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="variant in selected.variants" :key="variant.id" :class="{ 'is-selected': editingProduct?.id === variant.id }">
              <th scope="row">{{ variant.sku }}</th>
              <td v-if="selected.attributes.length">{{ attributeLabel(variant.attributes, selected.attributes) }}</td>
              <td>{{ variant.kind }}</td><td>{{ variant.unit_price }} {{ variant.currency }}</td><td>{{ variant.barcode ?? "—" }}</td><td>{{ variant.weight_grams ? `${variant.weight_grams} g` : "—" }}</td>
              <td><button class="edit-button" type="button" @click="editProduct(variant)">Details</button></td>
            </tr>
            <tr v-if="selected.variants.length === 0"><td :colspan="selected.attributes.length ? 7 : 6" class="muted">No variants yet.</td></tr>
          </tbody>
        </table>
      </div>

      <form v-if="selected.attributes.length" class="construction-stack" aria-label="Add variants" @submit.prevent="addVariants">
        <h3>Add variants</h3>
        <div class="finance-inline-form construction-form">
          <div><label for="matrix-prefix">SKU prefix</label><input id="matrix-prefix" v-model="matrix.prefix" required maxlength="40" /></div>
          <div v-for="name in selected.attributes" :key="name"><label :for="`matrix-${name}`">{{ name }} values (comma-separated)</label><input :id="`matrix-${name}`" v-model="matrix.values[name]" /></div>
          <div><label for="matrix-currency">Currency</label><select id="matrix-currency" v-model="matrix.currency"><option>EUR</option><option>GBP</option><option>USD</option></select></div>
          <div><label for="matrix-price">Unit price (net)</label><input id="matrix-price" v-model="matrix.unit_price" inputmode="decimal" required size="8" /></div>
        </div>
        <p v-if="typeof preview === 'string'" class="muted">{{ preview }}</p>
        <p v-else-if="preview" class="muted">New: {{ preview.map((variant) => variant.sku).join(", ") }}</p>
        <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving || !preview || typeof preview === 'string'">Add {{ Array.isArray(preview) ? preview.length : 0 }} variant(s)</button></div>
      </form>
      <p v-else class="muted">Products join this item through their details or the CSV import (column catalog_item).</p>

      <form v-if="editingProduct" class="construction-stack" aria-label="Product details" @submit.prevent="saveProduct">
        <h3>{{ editingProduct.sku }} details</h3>
        <div class="finance-inline-form construction-form">
          <div><label for="product-kind">Kind</label><select id="product-kind" v-model="productForm.kind"><option v-for="(label, key) in kindLabels" :key="key" :value="key">{{ label }}</option></select></div>
          <div><label for="product-barcode">Barcode (GTIN/EAN)</label><input id="product-barcode" v-model="productForm.barcode" inputmode="numeric" maxlength="14" /></div>
          <div><label for="product-weight">Weight (g)</label><input id="product-weight" v-model="productForm.weight_grams" inputmode="numeric" size="7" /></div>
          <div><label for="product-length">Length (mm)</label><input id="product-length" v-model="productForm.length_mm" inputmode="numeric" size="6" /></div>
          <div><label for="product-width">Width (mm)</label><input id="product-width" v-model="productForm.width_mm" inputmode="numeric" size="6" /></div>
          <div><label for="product-height">Height (mm)</label><input id="product-height" v-model="productForm.height_mm" inputmode="numeric" size="6" /></div>
          <div><label for="product-hs">HS code</label><input id="product-hs" v-model="productForm.hs_code" maxlength="13" size="10" /></div>
          <div><label for="product-origin">Country of origin</label><input id="product-origin" v-model="productForm.origin_country" maxlength="2" size="3" /></div>
        </div>
        <div class="construction-actions"><button class="edit-button" type="submit" :disabled="isSaving">Save details</button><button class="edit-button" type="button" @click="editingProduct = null">Close</button></div>
      </form>
      <fieldset v-if="editingProduct?.kind === 'bundle'" class="dms-fieldset">
        <legend>Bundle components</legend>
        <div v-for="(line, index) in components" :key="index" class="construction-line">
          <label :for="`component-${index}`" class="sr-only">Component</label>
          <select :id="`component-${index}`" v-model="line.product_id"><option value="">Product</option><option v-for="product in products.filter((item) => item.id !== editingProduct?.id)" :key="product.id" :value="String(product.id)">{{ product.sku }} {{ product.name }}</option></select>
          <label :for="`component-qty-${index}`" class="sr-only">Quantity</label><input :id="`component-qty-${index}`" v-model="line.quantity" inputmode="numeric" size="4" />
          <button class="edit-button danger-button" type="button" @click="components.splice(index, 1)">Remove</button>
        </div>
        <button class="edit-button" type="button" @click="components.push({ product_id: '', quantity: '1' })">Add component</button>
        <button class="edit-button" type="button" :disabled="isSaving" @click="saveComponents">Save bundle</button>
      </fieldset>

      <h3>Pictures</h3>
      <ul class="catalog-pictures">
        <li v-for="image in selected.images" :key="image.id">
          <img v-if="pictureUrls[image.id]" :src="pictureUrls[image.id]" :alt="image.alt_text" width="96" height="96" />
          <span>{{ image.alt_text }}</span>
          <button class="edit-button danger-button" type="button" @click="removePicture(image.id)">Remove</button>
        </li>
      </ul>
      <form class="finance-inline-form construction-form" aria-label="Add picture" @submit.prevent="uploadPicture">
        <div><label for="picture-file">Picture (JPEG, PNG or WebP, up to 5 MB)</label><input id="picture-file" type="file" accept="image/jpeg,image/png,image/webp" required @change="picture.file = ($event.target as HTMLInputElement).files?.[0] ?? null" /></div>
        <div class="construction-wide"><label for="picture-alt">Description for people who cannot see it</label><input id="picture-alt" v-model="picture.alt_text" required maxlength="255" /></div>
        <button class="edit-button" type="submit" :disabled="isSaving || !picture.file">Add picture</button>
      </form>
      <button class="edit-button" type="button" @click="selected = null">Close</button>
    </section>

    <section class="construction-section" aria-labelledby="categories-heading">
      <h2 id="categories-heading">Categories</h2>
      <ul class="detail-list"><li v-for="category in categories" :key="category.id">{{ category.path }} <span class="muted">{{ category.code }}</span></li></ul>
      <form class="finance-inline-form construction-form" aria-label="Add category" @submit.prevent="saveCategory">
        <div><label for="category-code">Code</label><input id="category-code" v-model="categoryForm.code" required maxlength="64" /></div>
        <div><label for="category-name">Name</label><input id="category-name" v-model="categoryForm.name" required maxlength="120" /></div>
        <div><label for="category-parent">Inside</label><select id="category-parent" v-model="categoryForm.parent_id"><option value="">Top level</option><option v-for="category in categories" :key="category.id" :value="String(category.id)">{{ category.path }}</option></select></div>
        <button class="edit-button" type="submit" :disabled="isSaving">Add category</button>
      </form>
    </section>

    <section class="construction-section" aria-labelledby="csv-heading">
      <h2 id="csv-heading">Import and export</h2>
      <p class="muted">One row per product, matched by SKU. Check a file first: an import with any faulty row stores nothing.</p>
      <div class="construction-actions">
        <button class="edit-button" type="button" @click="downloadFile('/ecommerce/catalog/export', 'catalog.csv').catch((error) => (errorMessage = errorText(error, 'Unable to export.')))">Export CSV</button>
        <label for="csv-file" class="sr-only">CSV file</label><input id="csv-file" type="file" accept=".csv,text/csv" @change="readCsv" />
        <button class="edit-button" type="button" :disabled="isSaving || !csvText" @click="importCsv(true)">Check file</button>
        <button class="edit-button" type="button" :disabled="isSaving || !csvText" @click="importCsv(false)">Import</button>
      </div>
      <div v-if="csvReport" role="status">
        <p>{{ csvReport.errors.length ? "Nothing was stored." : csvReport.dry_run ? "The file is fine; nothing was stored yet." : "Imported." }} {{ csvReport.created }} new, {{ csvReport.updated }} updated.</p>
        <ul v-if="csvReport.errors.length" class="detail-list"><li v-for="problem in csvReport.errors" :key="problem" class="error">{{ problem }}</li></ul>
      </div>
    </section>
  </div>
</template>
