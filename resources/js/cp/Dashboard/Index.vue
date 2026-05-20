<template>
  <div class="max-w-5xl mx-auto py-6 px-4">
    <header class="mb-6 flex items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight text-gray-900 dark:text-gray-100">
          {{ __('MailerLite') }}
        </h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
          {{ __('Overview of all MailerLite-enabled forms and their sync health.') }}
        </p>
      </div>
      <a
        :href="settingsUrl"
        class="text-sm text-purple-700 dark:text-purple-300 font-medium hover:underline whitespace-nowrap"
      >
        {{ __('Settings →') }}
      </a>
    </header>

    <!-- Empty state (D-09) -->
    <div
      v-if="forms.length === 0"
      class="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg shadow py-12 px-6"
    >
      <ui-empty-state-item
        icon="mailing-list"
        :heading="__('No MailerLite-enabled forms yet')"
        :description="__('Enable MailerLite on a form to start syncing subscribers.')"
      >
        <template #cta>
          <a href="/cp/forms" class="inline-block mt-4">
            <ui-button variant="default" size="base">{{ __('Go to Forms') }}</ui-button>
          </a>
        </template>
      </ui-empty-state-item>
    </div>

    <!-- Forms table -->
    <div
      v-else
      class="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg shadow overflow-hidden"
    >
      <ui-table>
        <thead>
          <tr class="bg-gray-100 dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700">
            <th
              scope="col"
              role="button"
              tabindex="0"
              :aria-sort="ariaSort('name')"
              class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3 ps-6 cursor-pointer select-none focus:outline-none"
              @click="toggleSort('name')"
              @keydown.enter.prevent="toggleSort('name')"
              @keydown.space.prevent="toggleSort('name')"
            >
              {{ __('Form') }} <span class="text-gray-400">{{ sortIndicator('name') }}</span>
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Status') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Groups') }}
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3">
              {{ __('Last Sync') }}
            </th>
            <th
              scope="col"
              role="button"
              tabindex="0"
              :aria-sort="ariaSort('failures')"
              class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3 cursor-pointer select-none focus:outline-none"
              @click="toggleSort('failures')"
              @keydown.enter.prevent="toggleSort('failures')"
              @keydown.space.prevent="toggleSort('failures')"
            >
              {{ __('Failures (24h)') }} <span class="text-gray-400">{{ sortIndicator('failures') }}</span>
            </th>
            <th scope="col" class="text-left text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300 p-3 pe-6">
              <!-- Empty header for action column -->
            </th>
          </tr>
        </thead>
        <tbody>
          <ui-table-row
            v-for="row in sortedForms"
            :key="row.handle"
            class="border-b border-gray-200 dark:border-gray-700 hover:bg-gray-100 dark:hover:bg-gray-800"
          >
            <ui-table-cell>
              <div class="ps-6">
                <a
                  :href="row.edit_url"
                  class="text-sm text-purple-700 dark:text-purple-300 hover:underline font-medium"
                >
                  {{ row.title }}
                </a>
                <p class="text-xs text-gray-400 mt-0.5">{{ row.handle }}</p>
              </div>
            </ui-table-cell>
            <ui-table-cell>
              <ui-badge
                :color="row.enabled ? 'green' : 'default'"
                :text="row.enabled ? __('Enabled') : __('Disabled')"
                size="default"
              />
            </ui-table-cell>
            <ui-table-cell>
              <div v-if="row.groups.length === 0" class="text-sm text-gray-400 dark:text-gray-500">—</div>
              <div v-else class="flex flex-wrap gap-1">
                <ui-badge
                  v-for="g in visibleGroups(row.groups)"
                  :key="g"
                  color="default"
                  size="sm"
                  :text="g"
                />
                <ui-badge
                  v-if="row.groups.length > 3"
                  color="default"
                  size="sm"
                  :text="'+' + (row.groups.length - 3) + ' more'"
                />
              </div>
            </ui-table-cell>
            <ui-table-cell>
              <span
                v-if="row.last_sync"
                :title="absoluteTime(row.last_sync)"
                class="text-sm text-gray-700 dark:text-gray-300 cursor-default"
              >
                {{ relativeTime(row.last_sync) }}
              </span>
              <span v-else class="text-sm text-gray-400 dark:text-gray-500">—</span>
            </ui-table-cell>
            <ui-table-cell>
              <span v-if="row.failure_count_24h === 0" class="text-sm text-gray-400 dark:text-gray-500">—</span>
              <span v-else class="text-sm text-red-600 dark:text-red-400 font-medium">{{ row.failure_count_24h }}</span>
            </ui-table-cell>
            <ui-table-cell>
              <div class="pe-6">
                <a
                  :href="row.activity_url"
                  class="text-sm text-purple-700 dark:text-purple-300 font-medium hover:underline"
                >
                  {{ __('View log') }}
                </a>
              </div>
            </ui-table-cell>
          </ui-table-row>
        </tbody>
      </ui-table>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';

const props = defineProps({
  forms: { type: Array, default: () => [] },
  settingsUrl: { type: String, required: true },
});

function __ (key) {
  return (typeof window !== 'undefined' && typeof window.__ === 'function') ? window.__(key) : key;
}

// D-01 — default sort: failures DESC, secondary form name ASC.
const sortKey = ref('failures');
const sortDir = ref('desc');

function toggleSort (key) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
  } else {
    sortKey.value = key;
    sortDir.value = key === 'failures' ? 'desc' : 'asc';
  }
}

function sortIndicator (key) {
  if (sortKey.value !== key) return '';
  return sortDir.value === 'asc' ? '↑' : '↓';
}

// WR-02 a11y — assistive-tech announces the current sort state. WAI-ARIA spec:
// 'ascending' | 'descending' | 'none'. Mirrors the visual sortIndicator.
function ariaSort (key) {
  if (sortKey.value !== key) return 'none';
  return sortDir.value === 'asc' ? 'ascending' : 'descending';
}

const sortedForms = computed(() => {
  const arr = [...props.forms];
  arr.sort((a, b) => {
    let primary = 0;
    if (sortKey.value === 'failures') {
      primary = a.failure_count_24h - b.failure_count_24h;
    } else if (sortKey.value === 'name') {
      primary = (a.title || '').localeCompare(b.title || '');
    }
    // WR-01 fix: apply direction ONLY to the primary axis. Previously the
    // direction flipped the combined (primary + secondary) result, so a
    // "failures DESC" tie broke as "name DESC" instead of the documented
    // "name ASC" — the default-state contract was inverted.
    primary = sortDir.value === 'desc' ? -primary : primary;
    if (primary !== 0) return primary;
    // Stable secondary — always ASC by name regardless of primary direction.
    return (a.title || '').localeCompare(b.title || '');
  });
  return arr;
});

// D-15 group display rule — show first 3 names, hide rest behind +N more chip.
function visibleGroups (groups) {
  return groups.slice(0, 3);
}

// Last-sync rendering — relative time with absolute tooltip; refresh every 60s.
const tickRef = ref(0);
let tickTimer = null;

onMounted(() => {
  tickTimer = setInterval(() => { tickRef.value++; }, 60_000);
});

onUnmounted(() => {
  if (tickTimer) clearInterval(tickTimer);
});

function relativeTime (iso) {
  // tickRef in dependency to refresh every 60s.
  // eslint-disable-next-line no-unused-expressions
  tickRef.value;
  if (!iso) return '—';
  const then = new Date(iso).getTime();
  const now = Date.now();
  const diffMs = now - then;
  if (Number.isNaN(then) || diffMs < 0) return new Date(iso).toLocaleString();
  const diffSec = Math.floor(diffMs / 1000);
  if (diffSec < 60) return diffSec <= 5 ? __('just now') : `${diffSec}s ago`;
  const diffMin = Math.floor(diffSec / 60);
  if (diffMin < 60) return `${diffMin} min ago`;
  const diffHr = Math.floor(diffMin / 60);
  if (diffHr < 24) return `${diffHr}h ago`;
  const diffDay = Math.floor(diffHr / 24);
  if (diffDay < 30) return `${diffDay}d ago`;
  return new Date(iso).toLocaleDateString();
}

function absoluteTime (iso) {
  if (!iso) return '';
  return new Date(iso).toLocaleString();
}
</script>
