<template>
  <div class="max-w-5xl mx-auto py-6 px-4">
    <header class="mb-6">
      <a
        :href="dashboardUrl"
        class="inline-block mb-2 text-sm text-purple-700 dark:text-purple-300 font-medium hover:underline"
      >{{ __('← All forms') }}</a>
      <h1 class="text-2xl font-semibold tracking-tight text-gray-900 dark:text-gray-100">
        {{ __('Activity Log') }} — {{ form.title }}
      </h1>
      <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
        {{ __('Every sync attempt for this form. Failures can be retried individually.') }}
      </p>
    </header>

    <!-- Empty state (D-10) -->
    <div
      v-if="entries.length === 0"
      class="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg shadow py-12 px-6"
    >
      <ui-empty-state-item
        icon="mailing-list"
        :heading="__('No sync activity yet')"
        :description="__('Submit the form to populate this view.')"
      />
    </div>

    <!-- Activity table -->
    <div
      v-else
      class="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg shadow overflow-hidden"
    >
      <ui-table>
        <thead>
          <tr class="bg-gray-100 dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700">
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3 ps-6">
              {{ __('Time') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Status') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Payload') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Error') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3 pe-6">
              <!-- Empty action header -->
            </th>
          </tr>
        </thead>
        <tbody>
          <ui-table-row
            v-for="entry in entries"
            :key="entry.id"
            class="border-b border-gray-200 dark:border-gray-700 hover:bg-gray-100 dark:hover:bg-gray-800"
          >
            <ui-table-cell>
              <span class="ps-6 text-sm text-gray-700 dark:text-gray-300 whitespace-nowrap">
                {{ formatTime(entry.created_at) }}
              </span>
            </ui-table-cell>
            <ui-table-cell>
              <ui-badge
                :color="statusColor(entry.status)"
                :text="statusLabel(entry.status)"
                size="default"
              />
            </ui-table-cell>
            <ui-table-cell>
              <button
                v-if="hasPayload(entry.payload)"
                type="button"
                class="font-mono text-xs text-gray-600 dark:text-gray-400 text-left bg-transparent border-0 p-0 cursor-pointer focus:outline-none"
                :aria-label="__('Show full sync payload')"
                @click="openPayloadModal(entry)"
              >
                {{ truncatePayload(entry.payload) }}
              </button>
              <span v-else class="text-sm text-gray-400 dark:text-gray-500">—</span>
            </ui-table-cell>
            <ui-table-cell>
              <span
                v-if="entry.error_message"
                class="text-xs text-red-600 dark:text-red-400"
                :title="entry.error_message"
              >
                {{ truncateError(entry.error_message) }}
              </span>
              <span v-else class="text-sm text-gray-400 dark:text-gray-500">—</span>
            </ui-table-cell>
            <ui-table-cell>
              <div class="pe-6">
                <ui-button
                  v-if="entry.can_retry"
                  variant="default"
                  size="sm"
                  :loading="!!isRetrying[entry.id]"
                  :disabled="!!isRetrying[entry.id]"
                  @click="onRetry(entry)"
                >
                  {{ __('Retry') }}
                </ui-button>
              </div>
            </ui-table-cell>
          </ui-table-row>
        </tbody>
      </ui-table>
    </div>

    <!-- Payload modal (Surface 3) -->
    <ui-modal
      :open="payloadModalOpen"
      @update:open="payloadModalOpen = $event"
      :title="__('Sync Payload')"
      dismissible
    >
      <div class="px-6 py-4">
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-3">
          {{ __('Redacted payload sent to MailerLite. Sensitive fields are masked.') }}
        </p>
        <div v-if="selectedEntry" class="mb-3 flex items-center gap-2">
          <ui-badge
            :color="statusColor(selectedEntry.status)"
            :text="statusLabel(selectedEntry.status)"
            size="default"
          />
          <span class="text-xs text-gray-500 dark:text-gray-400">
            {{ formatTime(selectedEntry.created_at) }}
          </span>
        </div>
        <pre
          v-if="selectedEntry"
          class="text-xs font-mono bg-gray-100 dark:bg-gray-800 rounded-lg p-3 overflow-auto max-h-80 whitespace-pre-wrap break-all text-gray-800 dark:text-gray-200"
        >{{ JSON.stringify(selectedEntry.payload || {}, null, 2) }}</pre>
      </div>
    </ui-modal>
  </div>
</template>

<script setup>
import { ref, getCurrentInstance } from 'vue';

const { $axios, $toast } = getCurrentInstance().appContext.config.globalProperties;

const props = defineProps({
  form: { type: Object, required: true },
  entries: { type: Array, default: () => [] },
  dashboardUrl: { type: String, required: true },
});

function __ (key) {
  return (typeof window !== 'undefined' && typeof window.__ === 'function') ? window.__(key) : key;
}

// ── Status helpers (D-05) ───────────────────────────────────────────
function statusColor (status) {
  if (status === 'success') return 'green';
  if (status === 'transient_failure') return 'amber';
  if (status === 'permanent_failure') return 'red';
  return 'default';
}

function statusLabel (status) {
  if (status === 'success') return __('Success');
  if (status === 'transient_failure') return __('Failed — retryable');
  if (status === 'permanent_failure') return __('Failed — permanent');
  return status;
}

// ── Time formatting (UI-SPEC §Surface 2 column 1: YYYY-MM-DD HH:mm:ss local) ──
function formatTime (iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

// ── Payload truncation (D-06) ───────────────────────────────────────
function hasPayload (p) {
  return p && typeof p === 'object' && Object.keys(p).length > 0;
}

function truncatePayload (p) {
  const s = JSON.stringify(p || {});
  return s.length > 80 ? s.slice(0, 80) + '…' : s;
}

function truncateError (msg) {
  if (!msg) return '';
  return msg.length > 120 ? msg.slice(0, 120) + '…' : msg;
}

// ── Payload modal state (Surface 3) ─────────────────────────────────
const payloadModalOpen = ref(false);
const selectedEntry = ref(null);

function openPayloadModal (entry) {
  selectedEntry.value = entry;
  payloadModalOpen.value = true;
}

// ── Retry state machine (D-07 + D-08 + D-11) ───────────────────────
const isRetrying = ref({});

async function onRetry (entry) {
  if (isRetrying.value[entry.id]) return;
  isRetrying.value[entry.id] = true;
  try {
    await $axios.post(entry.retry_url);
    $toast.success(__('Retry dispatched.'));
  } catch (err) {
    if (err && err.response && err.response.status === 429) {
      $toast.error(__('Retry rate limit reached — try again in a moment.'));
    } else {
      $toast.error(__("Couldn't dispatch retry — please try again."));
    }
  } finally {
    isRetrying.value[entry.id] = false;
  }
}
</script>
